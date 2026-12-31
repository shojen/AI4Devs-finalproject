<?php

// Story 0107 (T-12, T-12b, T-12c, T-13, T-27, T-28, T-29, T-30, T-33; FD-7, FD-8, FD-9) -- the refund money cap, from one place:
// `Order::maxRefundableAmount()` = min(value of the still-refundable units, remaining base of the collected live standard
// invoices); an order that never had an invoice uses its `collected_amount` instead. RecordRefund enforces exactly that
// number on the key `items`, after the unit, stock-return and out-of-date refusals.

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\FormatInvoiceMoney;
use App\Actions\Orders\RecordRefund;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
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
 * An order of 1000.00 in 100000 pins of 0.01, so a refund can sit exactly one cent above the maximum.
 *
 * @return list<array{0: string, 1: string, 2: int, 3: string}>
 */
function pinLines(): array
{
    return [['Pin', 'PIN-1', 100000, '0.01']];
}

/**
 * Arrange one of the refundable situations of T-12.
 */
function capSituation(string $situation, ?string $taxRate, string $shipping): Order
{
    $order = Correcting::order(pinLines(), $taxRate, $shipping);

    switch ($situation) {
        case 'paid':
            Correcting::invoice($order, null, true);
            break;
        case 'partially refunded':
            Correcting::invoice($order, null, true);
            Correcting::refund($order, 20000);
            break;
        case 'partially paid':
            Correcting::invoice($order, '600.00', true);
            break;
        case 'legacy paid':
        case 'legacy partially refunded':
            $order->forceFill(['payment_status' => PaymentStatus::Paid, 'collected_amount' => $order->total])->save();

            if ($situation === 'legacy partially refunded') {
                Correcting::refund($order, 20000);
            }
            break;
    }

    return $order->fresh();
}

/**
 * The cap the story defines, computed from the stored rows (FD-7), independently of the method under test.
 */
function expectedCap(Order $order): string
{
    $units = '0.00';

    foreach ($order->items as $item) {
        $units = bcadd($units, bcmul((string) $item->unit_price, (string) ($item->quantity - $item->refunded_quantity), 2), 2);
    }

    $invoices = Invoice::query()->where('order_id', $order->id)->get();

    if ($invoices->isEmpty()) {
        return bccomp((string) $order->collected_amount, $units, 2) < 0 ? (string) $order->collected_amount : $units;
    }

    $remaining = '0.00';

    foreach ($invoices->where('type', InvoiceType::Standard)->whereNotNull('collected_at')->whereNull('voided_at') as $invoice) {
        $remaining = bcadd($remaining, Correcting::chainSums($invoice)['base'], 2);
    }

    return bccomp($remaining, $units, 2) < 0 ? $remaining : $units;
}

dataset('cap_situations', function () {
    foreach (['paid', 'partially refunded', 'partially paid', 'legacy paid', 'legacy partially refunded'] as $situation) {
        foreach ([null, '21.000'] as $taxRate) {
            foreach (['0.00', '32.00'] as $shipping) {
                yield "$situation, tax ".($taxRate ?? 'null').", shipping $shipping" => [$situation, $taxRate, $shipping];
            }
        }
    }
});

test('the refund is accepted at the maximum and refused one cent above it, on items, with nothing written and no stock moved even with a restock requested (T-12, T-12b)', function (string $situation, ?string $taxRate, string $shipping) {
    $order = capSituation($situation, $taxRate, $shipping);
    $max = $order->maxRefundableAmount();
    $units = (int) bcmul($max, '100', 0);
    $world = Correcting::world();

    expect($max)->toBe(expectedCap($order))
        ->and(bccomp($max, '0.00', 2))->toBe(1);

    $line = Correcting::line($order);
    $outstanding = $line->quantity - $line->refunded_quantity;
    $errors = Collecting::errors(fn () => Correcting::refund($order, $units + 1, 0, [$line->id => $units + 1]));

    expect($errors)->toHaveKey('items')
        ->and(Correcting::world())->toBe($world);

    // One more pin stays within the units only while the money cap is the binding one; when the cap equals the value of every
    // outstanding unit, the cent above it is necessarily refused by the unit guard first (T-13), which has its own test.
    if ($units < $outstanding) {
        expect($errors['items'][0])->toContain((new FormatInvoiceMoney)($max, 'en'));

        app()->setLocale('es');
        $spanishErrors = Collecting::errors(fn () => Correcting::refund($order, $units + 1, 0, [$line->id => $units + 1]));
        app()->setLocale('en');

        expect($spanishErrors['items'][0])->toContain((new FormatInvoiceMoney)($max, 'es'));
    }

    $stockBefore = Product::query()->pluck('stock', 'id')->all();
    Correcting::refund($order, $units, 0, [$line->id => $units]);

    expect((string) $order->fresh()->refunded_amount)->toBe(bcadd((string) $order->refunded_amount, $max, 2))
        ->and(Product::query()->pluck('stock', 'id')->all())->not->toBe($stockBefore)
        ->and(Collecting::errors(fn () => Correcting::refund($order, 1)))->toHaveKey('items')
        ->and($order->fresh()->maxRefundableAmount())->toBe('0.00');
})->with('cap_situations');

test('on a taxed order the refund is limited to the goods collected: 605.00 of 1210.00 allows 500.00 of goods (T-12)', function () {
    $order = Correcting::order([['Vase', 'V-1', 10, '100.00']], '21.000');
    $invoice = Correcting::invoice($order, '605.00', true);

    expect($invoice->subtotal)->toBe('500.00')
        ->and($invoice->tax_amount)->toBe('105.00')
        ->and($order->fresh()->maxRefundableAmount())->toBe('500.00');

    $world = Correcting::world();
    $errors = Collecting::errors(fn () => Correcting::refund($order, 6));

    expect($errors['items'][0])->toContain('€500.00')
        ->and(Correcting::world())->toBe($world);

    Correcting::refund($order, 5);

    expect(Correcting::correctives($order)->sole()->total)->toBe('-500.00');
});

test('T-12c: an order whose only invoice was voided by a refund has a maximum of 0.00 and refuses a further refund, never falling back to the legacy branch', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    $invoice = Correcting::invoice($order, '600.00', true);

    Correcting::refund($order, 6);

    expect($invoice->fresh()->voided_at)->not->toBeNull()
        ->and($order->fresh()->maxRefundableAmount())->toBe('0.00');

    $world = Correcting::world();
    $errors = Collecting::errors(fn () => Correcting::refund($order, 1, 1));

    expect($errors)->toHaveKey('items')
        ->and(Correcting::world())->toBe($world);
});

test('an order that never had an invoice uses its collected amount as the cap (T-12, legacy branch)', function () {
    $order = Correcting::order(overrides: ['payment_status' => PaymentStatus::Paid, 'collected_amount' => '300.00']);

    expect($order->maxRefundableAmount())->toBe('300.00')
        ->and(Collecting::errors(fn () => Correcting::refund($order, 4)))->toHaveKey('items');

    Correcting::refund($order, 3);

    expect($order->fresh()->refunded_amount)->toBe('300.00');
});

// --- Refusal precedence (T-13) ---------------------------------------------------------------------

test('when the unit cap and the money cap are both violated the unit message wins, as one exception (T-13)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '600.00', true);

    expect(Collecting::errors(fn () => Correcting::refund($order, 11)))->toBe(['items' => [__('orders.refunds.exceeds_outstanding_units')]]);
});

test('a refused restock beats the out-of-date refusal, which beats the money cap (T-13)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '600.00', true);
    $line = Correcting::line($order);

    expect(Collecting::errors(fn () => Correcting::refund($order, 7, 0, [$line->id => 8])))->toHaveKey('stock_returns');

    $order->forceFill(['invoice_out_of_date_at' => now()])->save();

    expect(Collecting::errors(fn () => Correcting::refund($order, 7)))->toBe(['items' => [__('invoices.errors.out_of_date')]]);
});

test('an out-of-date order cannot be refunded and nothing is written (T-30)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    $order->forceFill(['invoice_out_of_date_at' => now()])->save();
    $world = Correcting::world();

    expect(Collecting::errors(fn () => Correcting::refund($order, 1)))->toBe(['items' => [__('invoices.errors.out_of_date')]])
        ->and(Correcting::world())->toBe($world);
});

// --- Authorization and payload (T-27, T-28, T-29, T-33) ---------------------------------------------

test('orders.refund alone, without any invoices.* permission, still issues the correctives (T-27, FD-14)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);

    Correcting::refund($order, 1);

    expect($this->actor->getAllPermissions()->pluck('name')->all())->toBe(['orders.refund'])
        ->and(Correcting::correctives($order))->toHaveCount(1);
});

test('without orders.refund the refusal comes first and nothing is issued (T-28)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    Numbering::actingWith('orders.view');
    $world = Correcting::world();

    expect(fn () => Correcting::refund($order, 1))->toThrow(AuthorizationException::class)
        ->and(Correcting::world())->toBe($world);
});

test('a client-supplied reason, amount, invoice id or actor is ignored and foreign lines are still refused (T-29)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    $other = Correcting::order();
    $foreign = Correcting::line($other)->id;

    app(RecordRefund::class)($order->fresh(), [Correcting::line($order)->id => 1], 'fraud, invoice '.$foreign);

    $corrective = Correcting::correctives($order)->sole();

    expect($corrective->reason)->toBe(InvoiceCorrectionReason::Refund)
        ->and($corrective->issued_by)->toBe($this->actor->id)
        ->and(Refund::query()->sole()->reason)->toBeNull()
        ->and(Collecting::errors(fn () => app(RecordRefund::class)($order->fresh(), [$foreign => 1])))->toBe(['items' => [__('orders.refunds.item_not_owned')]]);
});

test('a corrective is never collectable and never changes once issued (T-33)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    Correcting::refund($order, 1);
    $corrective = Correcting::correctives($order)->sole();
    $this->actor->givePermissionTo('invoices.collect');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(Collecting::errors(fn () => app(CollectInvoice::class)($corrective, Collecting::method(), OrderPaymentType::Card)))->toBe(['invoice' => [__('invoices.errors.collect_corrective')]])
        ->and(fn () => $corrective->forceFill(['total' => '-1.00'])->save())->toThrow(LogicException::class);
});

test('the maximum is never above the collected amount, whatever the order (T-12b)', function () {
    $order = Invoicing::order([['Pin', 'PIN-1', 100000, '0.01']], '21.000', '32.00');
    Correcting::invoice($order, '700.00', true);

    expect(bccomp($order->fresh()->maxRefundableAmount(), (string) $order->fresh()->collected_amount, 2))->toBeLessThanOrEqual(0);
});
