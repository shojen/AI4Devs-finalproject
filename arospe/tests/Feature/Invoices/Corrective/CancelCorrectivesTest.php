<?php

// Story 0107 (T-8, T-10, T-15, T-19, T-25, T-25b, T-26, T-27; U-9, U-12, FD-8, FD-10, FD-11) -- cancelling voids every live
// invoice with one full-remaining corrective each, is refused while any invoice is collected (U-9) and is allowed for a
// "Partially refunded" order once nothing collected remains (U-12). Real CancelOrder, real invoices.

use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceLineKind;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\OrderCancellationBlockedException;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    $this->actor = Correcting::canceller();
});

/**
 * The 1000.00 order of the story: goods 800.00, tax 168.00, shipping 32.00.
 */
function taxedShippedOrder(): Order
{
    return Correcting::order([['Large vase', 'VASE-1', 1, '800.00']], '21.000', '32.00');
}

function zeroFigures(): array
{
    return ['billable' => '0.00', 'collected' => '0.00', 'debt' => '0.00', 'uninvoiced' => '0.00'];
}

// --- Cancelling an invoiced order (T-8) -------------------------------------------------------------

test('cancelling a pending order voids each uncollected invoice with its own corrective taking its exact base, tax and shipping (T-8, U-9)', function () {
    $order = taxedShippedOrder();
    $first = Correcting::invoice($order, '600.00');
    $second = Correcting::invoice($order, '400.00');

    Correcting::cancel($order);

    $correctives = Correcting::correctives($order);
    $fresh = $order->fresh();

    expect($correctives)->toHaveCount(2)
        ->and($correctives->pluck('corrects_invoice_id')->all())->toBe([$first->id, $second->id])
        ->and($correctives->pluck('number')->all())->toBe(['R2026-00001', 'R2026-00002'])
        ->and($fresh->status)->toBe(OrderStatus::Cancelled)
        ->and($fresh->payment_status)->toBe(PaymentStatus::PendingPayment)
        ->and(array_intersect_key(Correcting::figures($order), zeroFigures()))->toBe(zeroFigures());

    foreach ([[$first, $correctives[0]], [$second, $correctives[1]]] as [$invoice, $corrective]) {
        expect($corrective->reason)->toBe(InvoiceCorrectionReason::OrderCancelled)
            ->and($corrective->issued_by)->toBe($this->actor->id)
            ->and($corrective->collected_at)->toBeNull()
            ->and($corrective->subtotal)->toBe(bcmul($invoice->subtotal, '-1', 2))
            ->and($corrective->tax_amount)->toBe(bcmul($invoice->tax_amount, '-1', 2))
            ->and($corrective->shipping_amount)->toBe(bcmul($invoice->shipping_amount, '-1', 2))
            ->and($corrective->total)->toBe(bcmul($invoice->total, '-1', 2))
            ->and($invoice->fresh()->voided_at)->not->toBeNull();
    }
});

test('an itemised invoice is mirrored line by line by its voiding corrective, a concept-line invoice by one line (T-8, FD-10)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '50.00']], '21.000');
    $itemised = Correcting::invoice($order, null);

    Correcting::cancel($order);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->lines)->toHaveCount($itemised->lines->count())
        ->and($corrective->lines->every(fn ($line): bool => $line->kind === InvoiceLineKind::Item && bccomp($line->line_total, '0.00', 2) <= 0))->toBeTrue()
        ->and($corrective->lines->pluck('sku')->sort()->values()->all())->toBe($itemised->lines->pluck('sku')->sort()->values()->all());

    $concept = Correcting::order();
    Correcting::invoice($concept, '300.00');

    Correcting::cancel($concept);

    expect(Correcting::correctives($concept)->sole()->lines)->toHaveCount(1);
});

test('cancelling an order without an invoice behaves exactly as before: no corrective, no number, no numbering lock (T-8)', function () {
    $order = Correcting::order();
    $counters = Numbering::snapshot();

    $statements = Correcting::statements(fn () => Correcting::cancel($order));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(Correcting::correctives($order))->toHaveCount(0)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'invoice_sequences') || str_contains($sql, 'invoice_settings'))->all())->toBe([]);
});

test('cancelling a legacy paid order without an invoice leaves its payment status and collected amount as they were (T-8)', function () {
    $order = Correcting::order(overrides: ['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);

    Correcting::cancel($order);

    $fresh = $order->fresh();

    expect($fresh->status)->toBe(OrderStatus::Cancelled)
        ->and($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->collected_amount)->toBe('1000.00')
        ->and(Correcting::correctives($order))->toHaveCount(0);
});

test('two uncollected invoices and a voided one: two correctives in invoice order, and with every invoice voided nothing is issued (T-19)', function () {
    $order = Correcting::order();
    $voided = Correcting::invoice($order, '200.00');
    $first = Correcting::invoice($order, '300.00');
    $second = Correcting::invoice($order, '500.00');
    Invoice::query()->whereKey($voided->id)->toBase()->update(['voided_at' => now()]);

    Correcting::cancel($order);

    expect(Correcting::correctives($order)->pluck('corrects_invoice_id')->all())->toBe([$first->id, $second->id]);

    $allVoided = Correcting::order();
    $only = Correcting::invoice($allVoided, null);
    Invoice::query()->whereKey($only->id)->toBase()->update(['voided_at' => now()]);
    $counters = Numbering::snapshot();

    Correcting::cancel($allVoided);

    expect(Correcting::correctives($allVoided))->toHaveCount(0)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and($allVoided->fresh()->status)->toBe(OrderStatus::Cancelled);
});

test('an out-of-date order can be cancelled: its invoices are voided and the mark is cleared (T-25b, FD-11)', function () {
    $order = Correcting::order();
    $invoice = Correcting::invoice($order, null);
    $order->forceFill(['invoice_out_of_date_at' => now()])->save();

    Correcting::cancel($order);

    expect($invoice->fresh()->voided_at)->not->toBeNull()
        ->and($order->fresh()->invoice_out_of_date_at)->toBeNull()
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(Correcting::correctives($order))->toHaveCount(1);
});

// --- A collected invoice blocks the cancellation (T-26, U-9) ----------------------------------------------

dataset('collected_cancellations', [
    'paid' => [fn (): Order => tap(Correcting::order(), fn (Order $o) => Correcting::invoice($o, null, true))],
    'partially paid' => [fn (): Order => tap(Correcting::order(), function (Order $o): void {
        Correcting::invoice($o, '600.00', true);
        Correcting::invoice($o, '400.00');
    })],
    'only a carried-over legacy invoice is collected' => [fn (): Order => tap(Correcting::order(), function (Order $o): void {
        $invoice = Correcting::invoice($o, null);
        Invoice::query()->whereKey($invoice->id)->toBase()->update([
            'collected_at' => now(), 'collection_payment_method_id' => Collecting::method()->id,
            'collection_type' => OrderPaymentType::Transfer->value, 'collection_carried_over' => true,
        ]);
        Collecting::sync($o);
    })],
]);

test('a collected live invoice refuses the cancellation on status with the owner text, before any stock moves, and nothing changes (T-26, U-9)', function (Closure $arrange) {
    $order = $arrange();
    $stock = Product::query()->pluck('stock', 'id')->all();
    $world = Correcting::world();

    $errors = Collecting::errors(fn () => Correcting::cancel($order, true));

    expect($errors)->toBe(['status' => [__('orders.cancellation.collected_invoices')]])
        ->and($errors['status'][0])->toBe('This order has collected invoices. Record a refund of the collected amount, or undo the collection if it was recorded by mistake.')
        ->and(Correcting::world())->toBe($world)
        ->and(Product::query()->pluck('stock', 'id')->all())->toBe($stock);

    app()->setLocale('es');

    expect(__('orders.cancellation.collected_invoices'))->not->toBe('orders.cancellation.collected_invoices')
        ->and(__('orders.cancellation.collected_invoices'))->not->toBe($errors['status'][0]);
})->with('collected_cancellations');

// --- "Partially refunded" with nothing collected (T-10, T-25, U-12) -----------------------------------------

test('a partially refunded order with nothing collected is cancelled and its uncollected invoice voided by a corrective, keeping its payment status (T-25, U-12)', function () {
    [$order, $collected, $open] = Correcting::partiallyRefundedNothingCollected();

    expect($order->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($order->collected_amount)->toBe('0.00');

    Correcting::cancel($order);

    $voiding = Correcting::correctives($order)->firstWhere('corrects_invoice_id', $open->id);
    $fresh = $order->fresh();

    expect($fresh->status)->toBe(OrderStatus::Cancelled)
        ->and($fresh->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($open->fresh()->voided_at)->not->toBeNull()
        ->and($voiding->reason)->toBe(InvoiceCorrectionReason::OrderCancelled)
        ->and($voiding->total)->toBe('-400.00')
        ->and(Correcting::correctives($order))->toHaveCount(2);
});

test('a partially refunded order is cancellable only with nothing collected and never once shipped or delivered (T-10, T-25, FD-8)', function (string $status, string $collected, bool $allowed) {
    $order = Correcting::order(overrides: ['status' => $status, 'payment_status' => PaymentStatus::PartiallyRefunded, 'collected_amount' => $collected, 'refunded_amount' => '100.00']);
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('Super Admin');
    $this->actingAs($superAdmin);

    expect($order->isManuallyCancellable())->toBe($allowed);

    if ($allowed) {
        Correcting::cancel($order);
        expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);

        return;
    }

    expect(fn () => Correcting::cancel($order))->toThrow(OrderCancellationBlockedException::class)
        ->and($order->fresh()->status->value)->toBe($status);
})->with([
    'pending, nothing collected' => ['pending', '0.00', true],
    'processing, nothing collected' => ['processing', '0.00', true],
    'pending, something collected' => ['pending', '0.01', false],
    'shipped, nothing collected' => ['shipped', '0.00', false],
    'delivered, nothing collected' => ['delivered', '0.00', false],
]);

// --- Authorization (T-27) ----------------------------------------------------------------------------------

test('without the cancel permission the existing refusal comes first and no corrective is issued (T-27)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null);
    Numbering::actingWith('orders.refund');
    $world = Correcting::world();

    expect(fn () => Correcting::cancel($order))->toThrow(AuthorizationException::class)
        ->and(Correcting::world())->toBe($world);
});

// --- Identity and look copied, never blocked by settings (T-15) ------------------------------------------------

test('a corrective copies the identity and look of the invoice it corrects, even after the settings changed or were cleared (T-15, FD-2)', function () {
    $order = Correcting::order();
    $invoice = Correcting::invoice($order, null);
    InvoiceSetting::query()->update(['issuer_legal_name' => null, 'issuer_address_line1' => 'Somewhere else 9', 'template' => 'classic', 'primary_color' => '#FF0000']);

    Correcting::cancel($order);

    $corrective = Correcting::correctives($order)->sole();

    foreach (['issuer_legal_name', 'issuer_tax_id', 'issuer_address_line1', 'issuer_city', 'recipient_name', 'recipient_tax_id', 'recipient_address_line1', 'template', 'primary_color', 'accent_color'] as $column) {
        expect($corrective->{$column})->toBe($invoice->{$column}, $column);
    }

    expect($corrective->issuer_legal_name)->not->toBeNull()
        ->and($corrective->template)->toBe('modern');
});

test('a refund is not blocked by cleared issuer settings either and its corrective copies the original identity (T-15)', function () {
    $order = Correcting::order();
    $invoice = Correcting::invoice($order, null, true);
    InvoiceSetting::query()->update(['issuer_legal_name' => null, 'issuer_tax_id' => null]);
    Numbering::actingWith('orders.refund');

    Correcting::refund($order, 1);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->issuer_legal_name)->toBe($invoice->issuer_legal_name)
        ->and($corrective->issuer_tax_id)->toBe($invoice->issuer_tax_id);
});
