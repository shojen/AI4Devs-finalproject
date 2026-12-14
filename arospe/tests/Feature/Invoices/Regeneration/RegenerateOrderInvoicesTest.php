<?php

// Story 0108 (T-1..T-7, T-16, T-21, T-22, T-23, T-32; U-4, U-10, FD-5, FD-7, FD-8, FD-9) -- regenerating the invoices of an out-of-date
// order voids every live invoice with a corrective and issues new invoices for the real total, keeping what was collected as one
// collected (carried-over) invoice. Real action, real invoices, real numbering; money as strings.

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Actions\Invoices\VoidLiveInvoices;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceLineKind;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    $this->actor = Regenerating::regenerator();
});

// --- Happy path ---------------------------------------------------------------------------------------------------------

test('the owner\'s worked example: both invoices are corrected, a collected 600.00 and an uncollected 200.00 are issued, the order owes 200.00 and is current (T-1)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    $collectedAt = $first->collected_at;

    $result = Regenerating::run($order);

    $correctives = Correcting::correctives($order);
    $new = Regenerating::issued($order, [$first, $second]);
    $figures = Correcting::figures($order);

    expect($result)->toBeInstanceOf(Order::class)
        ->and($correctives->pluck('corrects_invoice_id')->all())->toBe([$first->id, $second->id])
        ->and($correctives->pluck('total')->all())->toBe(['-600.00', '-400.00'])
        ->and($correctives->every(fn (Invoice $corrective): bool => $corrective->reason === InvoiceCorrectionReason::OrderEdited))->toBeTrue()
        ->and($correctives[0]->isCollected())->toBeFalse()
        ->and($first->fresh()->voided_at)->not->toBeNull()
        ->and($second->fresh()->voided_at)->not->toBeNull()
        ->and($new)->toHaveCount(2)
        ->and($new->pluck('total')->all())->toBe(['600.00', '200.00'])
        ->and($new[0]->isCollected())->toBeTrue()
        ->and($new[0]->collection_carried_over)->toBeTrue()
        ->and($new[0]->collected_by)->toBe($this->actor->id)
        ->and($new[0]->collected_at->equalTo($collectedAt))->toBeTrue()
        ->and($new[0]->collection_payment_method_id)->toBe($first->collection_payment_method_id)
        ->and($new[0]->collection_type)->toBe($first->collection_type)
        ->and($new[1]->isCollected())->toBeFalse()
        ->and($figures['billable'])->toBe('800.00')
        ->and($figures['collected'])->toBe('600.00')
        ->and($figures['debt'])->toBe('200.00')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($order->fresh()->invoice_out_of_date_at)->toBeNull();
});

test('with nothing collected one corrective per live invoice and one new itemised uncollected invoice for the whole billable are issued (T-2)', function () {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00');
    $second = Correcting::invoice($order, '400.00');
    $order = Regenerating::edit($order, '800.00');

    Regenerating::run($order);

    $new = Regenerating::issued($order, [$first, $second]);

    expect(Correcting::correctives($order))->toHaveCount(2)
        ->and($new)->toHaveCount(1)
        ->and($new[0]->total)->toBe('800.00')
        ->and($new[0]->isCollected())->toBeFalse()
        ->and($new[0]->lines)->toHaveCount(1)
        ->and($new[0]->lines[0]->kind)->toBe(InvoiceLineKind::Item)
        ->and($new[0]->lines[0]->line_total)->toBe('800.00')
        ->and(Correcting::figures($order)['debt'])->toBe('800.00')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment);
});

test('several collected invoices are consolidated into one carried-over invoice with the latest collection date, method and type (T-3)', function () {
    $order = Correcting::order();
    $card = Regenerating::recollect(Correcting::invoice($order, '300.00', true), '2026-06-15 10:04:01', OrderPaymentType::Card->value);
    $transfer = Regenerating::recollect(Correcting::invoice($order, '200.00', true), '2026-06-15 10:04:05', OrderPaymentType::Transfer->value);
    $paypal = Regenerating::recollect(Correcting::invoice($order, '100.00', true), '2026-06-15 10:04:09', OrderPaymentType::Paypal->value);
    $open = Correcting::invoice($order, '100.00');
    $order = Regenerating::edit($order, '900.00');

    Regenerating::run($order);

    $new = Regenerating::issued($order, [$card, $transfer, $paypal, $open]);

    expect($new)->toHaveCount(2)
        ->and($new[0]->total)->toBe('600.00')
        ->and($new[0]->collection_type)->toBe(OrderPaymentType::Paypal->value)
        ->and($new[0]->collected_at->equalTo($paypal->collected_at))->toBeTrue()
        ->and($new[0]->collection_carried_over)->toBeTrue()
        ->and($new[1]->total)->toBe('300.00')
        ->and($new[1]->isCollected())->toBeFalse()
        ->and(Correcting::correctives($order))->toHaveCount(4);
});

test('with the same collection moment on two invoices the one with the highest invoice number supplies the type (T-3, FD-8)', function () {
    $order = Correcting::order();
    $low = Regenerating::recollect(Correcting::invoice($order, '300.00', true), '2026-06-15 10:04:01', OrderPaymentType::Card->value);
    $high = Regenerating::recollect(Correcting::invoice($order, '300.00', true), '2026-06-15 10:04:01', OrderPaymentType::Paypal->value);
    $order = Regenerating::edit($order, '900.00');

    Regenerating::run($order);

    expect(Regenerating::issued($order, [$low, $high])[0]->collection_type)->toBe(OrderPaymentType::Paypal->value);
});

test('raising the total keeps the collected invoice and adds the difference as an uncollected one: net invoiced equals the billable exactly (T-4)', function () {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00', true);
    $second = Correcting::invoice($order, '400.00');
    $order = Regenerating::edit($order, '1200.00');

    Regenerating::run($order);

    $new = Regenerating::issued($order, [$first, $second]);
    $figures = Correcting::figures($order);

    expect($new->pluck('total')->all())->toBe(['600.00', '600.00'])
        ->and($new[0]->isCollected())->toBeTrue()
        ->and($new[1]->isCollected())->toBeFalse()
        ->and($figures['collected'])->toBe('600.00')
        ->and($figures['debt'])->toBe('600.00')
        ->and($figures['uninvoiced'])->toBe('0.00')
        ->and(Invoicing::sum(Regenerating::live($order), 'total'))->toBe('1200.00');
});

test('when the billable equals the collected amount only the carried-over invoice is issued and the order is Paid with no debt (T-5)', function () {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00', true);
    $second = Correcting::invoice($order, '400.00');
    $order = Regenerating::edit($order, '600.00');

    Regenerating::run($order);

    $new = Regenerating::issued($order, [$first, $second]);

    expect($new)->toHaveCount(1)
        ->and($new[0]->total)->toBe('600.00')
        ->and($new[0]->isCollected())->toBeTrue()
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Correcting::figures($order)['debt'])->toBe('0.00');
});

test('a zero billable issues only correctives, clears the mark and leaves every figure at 0.00 (T-6)', function () {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00');
    $second = Correcting::invoice($order, '400.00');
    $order = Regenerating::edit($order, '0.00');

    Regenerating::run($order);

    expect(Regenerating::issued($order, [$first, $second]))->toHaveCount(0)
        ->and(Correcting::correctives($order))->toHaveCount(2)
        ->and($order->fresh()->invoice_out_of_date_at)->toBeNull()
        ->and(array_intersect_key(Correcting::figures($order), ['billable' => 1, 'collected' => 1, 'debt' => 1, 'uninvoiced' => 1]))
        ->toBe(['billable' => '0.00', 'collected' => '0.00', 'debt' => '0.00', 'uninvoiced' => '0.00']);
});

test('with refunds present each live invoice is voided for what remains, new invoices use concept lines and earlier refund correctives are untouched (T-7)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    $first = Correcting::invoice($order, '600.00', true);
    $second = Correcting::invoice($order, '400.00');
    Correcting::refunder();
    Correcting::refund($order, 1, 1);
    Regenerating::regenerator();
    $refundCorrectives = Correcting::correctives($order)->pluck('id')->all();
    $order = Regenerating::edit($order, '900.00');

    Regenerating::run($order);

    $newCorrectives = Correcting::correctives($order)->reject(fn (Invoice $corrective): bool => in_array($corrective->id, $refundCorrectives, true));
    $new = Regenerating::issued($order, [$first, $second]);

    expect($newCorrectives->every(fn (Invoice $corrective): bool => $corrective->reason === InvoiceCorrectionReason::OrderEdited))->toBeTrue()
        ->and(Invoicing::sum(Correcting::correctives($order)->where('corrects_invoice_id', $first->id), 'total'))->toBe('-600.00')
        ->and(Invoicing::sum(Correcting::correctives($order)->where('corrects_invoice_id', $second->id), 'total'))->toBe('-400.00')
        ->and($new->every(fn (Invoice $invoice): bool => $invoice->lines->count() === 1 && $invoice->lines[0]->kind !== InvoiceLineKind::Item))->toBeTrue()
        ->and(Correcting::correctives($order)->whereIn('id', $refundCorrectives))->toHaveCount(count($refundCorrectives))
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(Invoicing::sum(Regenerating::live($order), 'total'))->toBe($order->fresh()->billableAmount());
});

// --- Numbering and look (T-16, T-21, T-22) --------------------------------------------------------------------------------

test('numbers are consecutive in their series: correctives in the corrected invoices\' issue order, then the carried-over, then the remainder, with monotonic issue moments (T-16)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    $before = Numbering::snapshot();

    Regenerating::run($order);

    $after = Numbering::snapshot();
    $correctives = Correcting::correctives($order);
    $new = Regenerating::issued($order, [$first, $second]);
    $moments = collect([...$correctives, ...$new])->sortBy('sequence_number')->pluck('issued_at');

    expect($after['corrective']['last_number'])->toBe($before['corrective']['last_number'] + 2)
        ->and($after['standard']['last_number'])->toBe($before['standard']['last_number'] + 2)
        ->and($correctives->pluck('sequence_number')->all())->toBe([$before['corrective']['last_number'] + 1, $before['corrective']['last_number'] + 2])
        ->and($correctives->pluck('corrects_invoice_id')->all())->toBe([$first->id, $second->id])
        ->and($new->pluck('sequence_number')->all())->toBe([$before['standard']['last_number'] + 1, $before['standard']['last_number'] + 2])
        ->and($new[0]->issued_at->lessThanOrEqualTo($new[1]->issued_at))->toBeTrue()
        ->and($moments->count())->toBe(4);
});

test('two new invoices with concept lines split the amounts so the lines sum exactly on cent-edge totals (T-21)', function (string $goods, string $collected) {
    $order = Correcting::order([['Mug', 'MUG-1', 3, '100.00']], '21.000', '3.33');
    $first = Correcting::invoice($order, $collected, true);
    $second = Correcting::invoice($order, '10.00');
    $order = Regenerating::edit($order, $goods);

    Regenerating::run($order);

    $new = Regenerating::issued($order, [$first, $second]);

    expect($new)->toHaveCount(2);

    foreach ($new as $invoice) {
        // Shipping lives in the invoice header (0101b FD-6, invoices.md): the concept line carries base + tax only.
        expect(Invoicing::sum($invoice->lines, 'line_subtotal'))->toBe($invoice->subtotal)
            ->and(Invoicing::sum($invoice->lines, 'tax_amount'))->toBe($invoice->tax_amount)
            ->and(Invoicing::sum($invoice->lines, 'line_total'))->toBe(bcadd($invoice->subtotal, $invoice->tax_amount, 2))
            ->and(bcadd(bcadd($invoice->subtotal, $invoice->tax_amount, 2), $invoice->shipping_amount, 2))->toBe($invoice->total);
    }

    expect(Invoicing::sum($new, 'total'))->toBe($order->fresh()->billableAmount());
})->with([
    'odd cents 1' => ['100.03', '33.33'],
    'odd cents 2' => ['99.97', '0.07'],
    'odd cents 3' => ['250.01', '120.11'],
    'odd cents 4' => ['333.33', '111.11'],
    'odd cents 5' => ['1.01', '0.33'],
    'odd cents 6' => ['777.77', '259.25'],
]);

test('correctives carry the corrected invoice\'s issuer and look, new invoices the current settings (T-22)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    InvoiceSetting::query()->firstOrFail()->forceFill([
        'issuer_legal_name' => 'New Issuer SL',
        'template' => 'classic',
        'primary_color' => '#FF0000',
    ])->save();

    Regenerating::run($order);

    $correctives = Correcting::correctives($order);
    $new = Regenerating::issued($order, [$first, $second]);

    foreach ([[$first, $correctives[0]], [$second, $correctives[1]]] as [$corrected, $corrective]) {
        expect($corrective->issuer_legal_name)->toBe($corrected->issuer_legal_name)
            ->and($corrective->template)->toBe($corrected->template)
            ->and($corrective->primary_color)->toBe($corrected->primary_color);
    }

    foreach ($new as $invoice) {
        expect($invoice->issuer_legal_name)->toBe('New Issuer SL')
            ->and($invoice->template)->toBe('classic')
            ->and($invoice->primary_color)->toBe('#FF0000');
    }
});

// --- Collected-invoice edge cases (T-23, T-32) ----------------------------------------------------------------------------

test('a collected invoice with a null method or type is carried over with nulls (T-23)', function () {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00', true);
    $second = Correcting::invoice($order, '400.00');
    $first->forceFill(['collection_payment_method_id' => null, 'collection_type' => null])->save();
    $order = Regenerating::edit($order, '800.00');

    Regenerating::run($order);

    $carried = Regenerating::issued($order, [$first, $second])[0];

    expect($carried->collection_payment_method_id)->toBeNull()
        ->and($carried->collection_type)->toBeNull()
        ->and($carried->collection_carried_over)->toBeTrue()
        ->and($carried->collected_by)->toBe($this->actor->id);
});

test('the carried-over invoice behaves as any collected invoice afterwards: its collection can be undone while it has no corrective (T-23, T-32)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    Regenerating::run($order);
    $carried = Regenerating::issued($order, [$first, $second])[0];
    Regenerating::regenerator('invoices.collect');

    $undone = app(UndoInvoiceCollection::class)($carried);

    expect($undone->isCollected())->toBeFalse()
        ->and(Correcting::figures($order)['collected'])->toBe('0.00');
});

test('the collection of the carried-over invoice cannot be undone once it has a corrective (T-32)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    Regenerating::run($order);
    $carried = Regenerating::issued($order, [$first, $second])[0];
    Correcting::refunder();
    Correcting::refund($order, 1);
    Regenerating::regenerator('invoices.collect');

    expect(Collecting::errors(fn () => app(UndoInvoiceCollection::class)($carried->fresh())))->toHaveKey('invoice');
});

test('the carried-over invoice can be refunded like any collected invoice (T-32)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    Regenerating::run($order);
    Correcting::refunder();
    $carried = Regenerating::issued($order, [$first, $second])[0];

    Correcting::refund($order, 1);

    $refundCorrectives = Correcting::correctives($order)->where('reason', InvoiceCorrectionReason::Refund);

    expect($refundCorrectives->isNotEmpty())->toBeTrue()
        ->and($refundCorrectives->pluck('corrects_invoice_id')->all())->toContain($carried->id)
        ->and($order->fresh()->refunded_amount)->toBe('80.00');
});

test('an invoice that is not live (already voided) or a corrective is never voided again: only live standard invoices count (T-30)', function () {
    $order = Correcting::order();
    $voided = Correcting::invoice($order, '200.00');
    DB::transaction(function () use ($order): void {
        app(VoidLiveInvoices::class)(Order::query()->lockForUpdate()->findOrFail($order->id), InvoiceCorrectionReason::OrderEdited, false, null);
    });
    $live = Correcting::invoice($order, '300.00');
    $correctivesBefore = Correcting::correctives($order)->pluck('id')->all();
    $order = Regenerating::edit($order, '500.00');

    expect($voided->fresh()->voided_at)->not->toBeNull();

    Regenerating::run($order);

    $newCorrectives = Correcting::correctives($order)->reject(fn (Invoice $corrective): bool => in_array($corrective->id, $correctivesBefore, true));

    expect($correctivesBefore)->toHaveCount(1)
        ->and($newCorrectives->pluck('corrects_invoice_id')->all())->toBe([$live->id])
        ->and(Regenerating::issued($order, [$voided, $live]))->toHaveCount(1)
        ->and(Regenerating::issued($order, [$voided, $live])[0]->type)->toBe(InvoiceType::Standard);
});

test('the action signature takes only the order (T-31)', function () {
    $parameters = (new ReflectionMethod(RegenerateOrderInvoices::class, '__invoke'))->getParameters();

    expect($parameters)->toHaveCount(1)
        ->and($parameters[0]->getType()?->getName())->toBe(Order::class)
        ->and((string) (new ReflectionMethod(RegenerateOrderInvoices::class, '__invoke'))->getReturnType())->toBe(Order::class);
});

test('the order is re-read server-side: a stale in-memory order still regenerates against the stored state (T-31)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    $stale = $order->fresh();
    $stale->forceFill(['invoice_out_of_date_at' => null, 'total' => '1.00']);

    app(RegenerateOrderInvoices::class)($stale);

    expect(Regenerating::issued($order, [$first, $second])->pluck('total')->all())->toBe(['600.00', '200.00'])
        ->and(Collecting::snapshot($order)['order']['invoice_out_of_date_at'])->toBeNull();
});
