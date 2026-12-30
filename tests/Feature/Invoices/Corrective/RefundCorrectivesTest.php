<?php

// Story 0107 (T-1, T-2, T-3 end to end, T-4, T-5, T-6, T-9, T-9a, T-11, T-16, T-16b, T-17, T-18, T-31) -- a refund issues
// corrective invoices against the order's COLLECTED live standard invoices, newest first, base-only (tax-exclusive,
// FD-4), never beyond an invoice's remaining base (FD-6). Real RecordRefund, real invoices; the only factory-built
// invoices are the ones T-9 / T-9a name explicitly.

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Actions\Orders\RecordRefund;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceLineKind;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Order;
use App\Models\Refund;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    $this->actor = Correcting::refunder();
});

/**
 * The 1000.00 untaxed order of the Gherkin scenarios with two invoices (600.00 and 400.00), the given ones collected.
 *
 * @return array{0: Order, 1: Invoice, 2: Invoice}
 */
function twoInvoiceOrder(bool $firstCollected, bool $secondCollected): array
{
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00', $firstCollected);
    $second = Correcting::invoice($order, '400.00', $secondCollected);

    return [$order, $first, $second];
}

// --- Happy path ---------------------------------------------------------------------------------

test('a refund corrects the newest collected invoice with a signed corrective in its own series and keeps the debt at zero (T-1)', function () {
    [$order, $older, $newer] = twoInvoiceOrder(true, true);

    $result = Correcting::refund($order, 2);

    $corrective = Correcting::correctives($order)->sole();
    $figures = Correcting::figures($order);

    expect($corrective->type)->toBe(InvoiceType::Corrective)
        ->and($corrective->series)->toBe('corrective')
        ->and($corrective->number)->toBe('R2026-00001')
        ->and($corrective->corrects_invoice_id)->toBe($newer->id)
        ->and($corrective->reason)->toBe(InvoiceCorrectionReason::Refund)
        ->and($corrective->issued_by)->toBe($this->actor->id)
        ->and($corrective->total)->toBe('-200.00')
        ->and($corrective->collected_at)->toBeNull()
        ->and($older->fresh()->voided_at)->toBeNull()
        ->and($newer->fresh()->voided_at)->toBeNull()
        ->and($figures)->toBe(['billable' => '800.00', 'collected' => '800.00', 'debt' => '0.00', 'uninvoiced' => '0.00', 'refunded' => '200.00'])
        ->and($result->payment_status)->toBe(PaymentStatus::PartiallyRefunded);
});

test('on a partially paid order only a collected invoice is corrected, the uncollected one is untouched and the debt stays (T-2)', function () {
    [$order, $collected, $open] = twoInvoiceOrder(true, false);
    $openBefore = Collecting::row('invoices', $open->id);

    Correcting::refund($order, 2);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->corrects_invoice_id)->toBe($collected->id)
        ->and($corrective->total)->toBe('-200.00')
        ->and(Collecting::row('invoices', $open->id))->toBe($openBefore)
        ->and(Correcting::figures($order))->toBe(['billable' => '800.00', 'collected' => '400.00', 'debt' => '400.00', 'uninvoiced' => '0.00', 'refunded' => '200.00'])
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PartiallyRefunded);
});

test('a refund spilling over the newest invoice issues two correctives with two consecutive numbers (T-18, T-6)', function () {
    [$order, $older, $newer] = twoInvoiceOrder(true, true);
    $standardBefore = Numbering::snapshot()['standard'];

    Correcting::refund($order, 5);

    $correctives = Correcting::correctives($order);

    expect($correctives->pluck('number')->all())->toBe(['R2026-00001', 'R2026-00002'])
        ->and($correctives->pluck('corrects_invoice_id')->all())->toBe([$newer->id, $older->id])
        ->and($correctives->pluck('total')->all())->toBe(['-400.00', '-100.00'])
        ->and(Numbering::snapshot()['standard'])->toBe($standardBefore)
        ->and(Correcting::figures($order)['collected'])->toBe('500.00');
});

test('consecutive refunds consume consecutive corrective numbers and leave the standard counter alone (T-6)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    $standardBefore = Numbering::snapshot()['standard'];

    Correcting::refund($order, 1);
    Correcting::refund($order, 1);

    expect(Correcting::correctives($order)->pluck('number')->all())->toBe(['R2026-00001', 'R2026-00002'])
        ->and(Numbering::snapshot()['standard'])->toBe($standardBefore);
});

// --- Allocation, end to end (T-3) ---------------------------------------------------------------

test('refunds of any size are spread newest first, never beyond an invoice remaining base, summing exactly (T-3)', function (array $refunds, array $expected) {
    $order = Correcting::order([['Item', 'IT-1', 1000, '1.00']]);
    $oldest = Correcting::invoice($order, '400.00', true);
    $middle = Correcting::invoice($order, '300.00', true);
    $newest = Correcting::invoice($order, '300.00', true);

    foreach ($refunds as $units) {
        Correcting::refund($order, $units);
    }

    $net = fn (Invoice $invoice): string => Correcting::chainSums($invoice)['base'];
    $chains = [$net($newest), $net($middle), $net($oldest)];

    expect($chains)->toBe($expected)
        ->and(Correcting::correctives($order)->every(fn (Invoice $c): bool => bccomp($c->total, '0.00', 2) < 0))->toBeTrue()
        ->and(Correcting::figures($order)['refunded'])->toBe(number_format(array_sum($refunds), 2, '.', ''));
})->with([
    '100' => [[100], ['200.00', '300.00', '400.00']],
    '300' => [[300], ['0.00', '300.00', '400.00']],
    '350' => [[350], ['0.00', '250.00', '400.00']],
    '700' => [[700], ['0.00', '0.00', '300.00']],
    'the whole 1000' => [[1000], ['0.00', '0.00', '0.00']],
    'one cent worth: 1 unit' => [[1], ['299.00', '300.00', '400.00']],
    'a second refund continues where the first stopped' => [[250, 100], ['0.00', '250.00', '400.00']],
]);

// --- Lines (T-4) ---------------------------------------------------------------------------------

test('an itemised invoice taking the whole refund mirrors the refunded items with negative quantity and the refund id (T-4, FD-5)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '50.00']]);
    Correcting::invoice($order, null, true);
    $mugLine = Correcting::line($order, 0);

    Correcting::refund($order, 3);

    $corrective = Correcting::correctives($order)->sole();
    $refund = Refund::query()->where('order_item_id', $mugLine->id)->sole();
    $line = $corrective->lines->sole();

    expect($line->kind)->toBe(InvoiceLineKind::Item)
        ->and($line->order_item_id)->toBe($mugLine->id)
        ->and($line->refund_id)->toBe($refund->id)
        ->and((int) $line->quantity)->toBe(-3)
        ->and($line->unit_price)->toBe('100.00')
        ->and($line->line_subtotal)->toBe('-300.00');
});

test('a concept-line invoice, or a refund spilling over two invoices, gets one adjustment line per refund-row slice (T-4, FD-5)', function () {
    [$order, $older, $newer] = twoInvoiceOrder(true, true);

    Correcting::refund($order, 5);

    $refund = Refund::query()->sole();
    $correctives = Correcting::correctives($order);

    expect($correctives)->toHaveCount(2);

    foreach ([[$correctives[0], '400.00'], [$correctives[1], '100.00']] as [$corrective, $slice]) {
        $line = $corrective->lines->sole();

        expect($line->kind)->toBe(InvoiceLineKind::Adjustment)
            ->and($line->refund_id)->toBe($refund->id)
            ->and((int) $line->quantity)->toBe(-1)
            ->and($line->unit_price)->toBe($slice)
            ->and(str_contains($line->description, $order->order_number))->toBeTrue();
    }
});

// --- Tax-exclusive correctives (T-5, C-15) --------------------------------------------------------

test('C-15: a refund corrective carries only a base, whatever the order tax rate, and the corrected remaining falls by that base alone (T-5)', function (?string $taxRate) {
    $order = Correcting::order(taxRate: $taxRate, shipping: '32.00');
    $invoice = Correcting::invoice($order, null, true);

    Correcting::refund($order, 1);

    $corrective = Correcting::correctives($order)->sole();
    $chain = Correcting::chainSums($invoice);

    expect($corrective->subtotal)->toBe('-100.00')
        ->and(bccomp($corrective->tax_amount, '0.00', 2))->toBe(0)
        ->and(bccomp($corrective->shipping_amount, '0.00', 2))->toBe(0)
        ->and($corrective->total)->toBe('-100.00')
        ->and(bcsub($invoice->total, $chain['total'], 2))->toBe('100.00')
        ->and($chain['tax'])->toBe($invoice->tax_amount)
        ->and($chain['shipping'])->toBe($invoice->shipping_amount);
})->with([[null], ['21.000']]);

// --- Voiding by refund (T-16, T-16b) ---------------------------------------------------------------

test('a refund of an untaxed invoice full remaining voids it, 0.01 left does not, and a voided invoice is never a target again (T-16)', function () {
    $order = Correcting::order([['Item', 'IT-1', 1000, '1.00']]);
    $first = Correcting::invoice($order, '500.00', true);
    $second = Correcting::invoice($order, '500.00', true);

    Correcting::refund($order, 499);
    expect($second->fresh()->voided_at)->toBeNull()
        ->and(Correcting::chainSums($second)['base'])->toBe('1.00');

    Correcting::refund($order, 1);
    expect($second->fresh()->voided_at)->not->toBeNull()
        ->and($first->fresh()->voided_at)->toBeNull();

    Correcting::refund($order, 10);

    expect(Correcting::correctives($order)->where('corrects_invoice_id', $second->id))->toHaveCount(2)
        ->and(Correcting::correctives($order)->where('corrects_invoice_id', $first->id)->sole()->total)->toBe('-10.00');
});

test('a taxed invoice whose full remaining base is refunded is NOT voided and can no longer be targeted (T-16)', function () {
    $order = Correcting::order(taxRate: '21.000');
    $invoice = Correcting::invoice($order, null, true);

    Correcting::refund($order, 10);

    $chain = Correcting::chainSums($invoice);

    expect($invoice->fresh()->voided_at)->toBeNull()
        ->and($chain['base'])->toBe('0.00')
        ->and($chain['tax'])->toBe('210.00')
        ->and($order->fresh()->maxRefundableAmount())->toBe('0.00');
});

test('T-16b: a collected invoice voided by a refund keeps its five collection columns and can no longer be collected or uncollected (C-4, FD-3b)', function () {
    $order = Correcting::order();
    $invoice = Correcting::invoice($order, null, true);
    $this->actor->givePermissionTo('invoices.collect');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $collection = array_intersect_key(Collecting::row('invoices', $invoice->id), array_flip([
        'collected_at', 'collected_by', 'collection_payment_method_id', 'collection_type', 'collection_carried_over',
    ]));

    Correcting::refund($order, 10);

    $row = Collecting::row('invoices', $invoice->id);

    expect($row['voided_at'])->not->toBeNull()
        ->and(array_intersect_key($row, $collection))->toBe($collection)
        ->and(Correcting::correctives($order)->sole()->collected_at)->toBeNull()
        ->and($order->fresh()->collected_amount)->toBe('0.00')
        ->and(Collecting::errors(fn () => app(UndoInvoiceCollection::class)($invoice->fresh())))->toBe(['invoice' => [__('invoices.errors.collect_voided')]])
        ->and(Collecting::errors(fn () => app(CollectInvoice::class)($invoice->fresh(), Collecting::method(), OrderPaymentType::Card)))->toBe(['invoice' => [__('invoices.errors.collect_voided')]]);
});

test('mixed collected flags and voided invoices: only collected live standard invoices are candidates (T-17)', function () {
    $order = Correcting::order();
    $voided = Correcting::invoice($order, '300.00', true);
    $open = Correcting::invoice($order, '300.00');
    $collected = Correcting::invoice($order, '400.00', true);
    Invoice::query()->whereKey($voided->id)->toBase()->update(['voided_at' => now()]);
    Collecting::sync($order);

    Correcting::refund($order, 2);

    expect(Correcting::correctives($order)->sole()->corrects_invoice_id)->toBe($collected->id)
        ->and(Collecting::row('invoices', $open->id)['voided_at'])->toBeNull()
        ->and(Correcting::correctives($order)->where('corrects_invoice_id', $voided->id))->toHaveCount(0);
});

// --- Full refund voiding (T-9, T-9a) ------------------------------------------------------------------

/**
 * Orders of the T-9 family: two lines of 400.00 x 1, shipping as given; the invoices are built with the factory to the
 * exact figures of the story (the only factory-built invoices of this suite: no shipping-edit path exists to arrange
 * a later shipping-only invoice).
 *
 * @return array{0: Order, 1: Invoice, 2: Invoice}
 */
function nineOrder(string $shipping, array $a, array $b): array
{
    $order = Correcting::order([['Vase', 'V-1', 1, '400.00'], ['Bowl', 'B-1', 1, '400.00']], null, $shipping);
    $first = Invoice::factory()->standard()->forOrder($order)->collected()->withAmounts(...$a)
        ->create(['issued_at' => now()->subMinutes(2), 'sequence_year' => 2026]);
    $second = Invoice::factory()->standard()->forOrder($order)->withAmounts(...$b)
        ->create(['issued_at' => now()->subMinute(), 'sequence_year' => 2026]);

    foreach ([[$first, $a[0]], [$second, $b[0]]] as [$invoice, $base]) {
        InvoiceLine::factory()->adjustment($base)->create(['invoice_id' => $invoice->id]);
    }

    Collecting::sync($order);

    return [$order, $first, $second];
}

function refundBothLines(Order $order): Order
{
    return app(RecordRefund::class)($order->fresh(), [Correcting::line($order, 0)->id => 1, Correcting::line($order, 1)->id => 1]);
}

test('T-9: a full refund voids the collected invoice (collection kept) and the uncollected shipping-only invoice, then the real listener cancels without issuing anything', function () {
    [$order, $a, $b] = nineOrder('100.00', ['800.00'], ['0.00', '100.00']);

    refundBothLines($order);

    $correctives = Correcting::correctives($order);
    $onA = $correctives->firstWhere('corrects_invoice_id', $a->id);
    $onB = $correctives->firstWhere('corrects_invoice_id', $b->id);

    expect($correctives)->toHaveCount(2)
        ->and($onA->total)->toBe('-800.00')
        ->and($onA->reason)->toBe(InvoiceCorrectionReason::Refund)
        ->and($a->fresh()->voided_at)->not->toBeNull()
        ->and($a->fresh()->collected_at)->not->toBeNull()
        ->and($onB->reason)->toBe(InvoiceCorrectionReason::OrderCancelled)
        ->and($onB->shipping_amount)->toBe('-100.00')
        ->and($onB->collected_at)->toBeNull()
        ->and($b->fresh()->voided_at)->not->toBeNull()
        ->and($onA->issued_by)->toBe($this->actor->id)
        ->and($onB->issued_by)->toBe($this->actor->id)
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Refunded)
        ->and(Correcting::figures($order)['debt'])->toBe('0.00');
});

test('T-9 variant: when the collected invoice carries shipping it keeps that remainder, stays live and collected, and the extra-shipping invoice is voided', function () {
    [$order, $a, $b] = nineOrder('150.00', ['800.00', '100.00'], ['0.00', '50.00']);

    refundBothLines($order);

    $onA = Correcting::correctives($order)->firstWhere('corrects_invoice_id', $a->id);

    expect($onA->total)->toBe('-800.00')
        ->and($a->fresh()->voided_at)->toBeNull()
        ->and($a->fresh()->collected_at)->not->toBeNull()
        ->and(Correcting::chainSums($a)['shipping'])->toBe('100.00')
        ->and($b->fresh()->voided_at)->not->toBeNull()
        ->and(Correcting::correctives($order)->firstWhere('corrects_invoice_id', $b->id)->shipping_amount)->toBe('-50.00');
});

test('T-9a: a full refund is refused while goods sit on an uncollected invoice, naming the collected base, and a smaller refund passes (C-3)', function () {
    [$order, $a, $b] = nineOrder('200.00', ['640.00', '160.00'], ['160.00', '40.00']);
    $world = Correcting::world();

    $errors = Collecting::errors(fn () => refundBothLines($order));

    expect($errors)->toHaveKey('items')
        ->and($errors['items'][0])->toContain('€640.00')
        ->and(Correcting::world())->toBe($world);

    app(RecordRefund::class)($order->fresh(), [Correcting::line($order, 0)->id => 1]);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->corrects_invoice_id)->toBe($a->id)
        ->and($corrective->subtotal)->toBe('-400.00')
        ->and(Correcting::chainSums($a)['base'])->toBe('240.00')
        ->and(Correcting::chainSums($a)['shipping'])->toBe('160.00')
        ->and($b->fresh()->voided_at)->toBeNull();
});

// --- Log line and legacy follow-ups (T-11, T-31) ----------------------------------------------------

test('the refund log line names the corrective numbers (T-11)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    Log::spy();

    Correcting::refund($order, 1);

    Log::shouldHaveReceived('info')->withArgs(fn (mixed ...$arguments): bool => str_contains(json_encode($arguments), 'R2026-00001'))->atLeast()->once();
});

test('a legacy refund then a first invoice: a later refund corrects that invoice with a concept line and the old refund gets no corrective (T-31)', function () {
    $order = Correcting::order(overrides: ['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);
    Correcting::refund($order, 2);
    expect(Correcting::correctives($order))->toHaveCount(0);

    $invoice = Correcting::invoice($order, null, true);
    Correcting::refund($order, 1);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->corrects_invoice_id)->toBe($invoice->id)
        ->and($corrective->total)->toBe('-100.00')
        ->and($corrective->lines->sole()->kind)->toBe(InvoiceLineKind::Adjustment)
        ->and(Refund::query()->count())->toBe(2)
        ->and(InvoiceLine::query()->whereNotNull('refund_id')->count())->toBe(1)
        ->and(Invoicing::invoicesOf($order))->toHaveCount(2);
});
