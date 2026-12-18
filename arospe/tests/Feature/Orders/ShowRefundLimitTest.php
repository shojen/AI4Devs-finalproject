<?php

// Story 0109c (T-8..T-12) -- the refund modal shows the maximum refundable amount, the running refund total and
// keeps confirm disabled while the selection exceeds the maximum; a forged submission above it is refused in the
// dialog. Phase 3 red step: the refundCap, selectedRefundTotal and refundExceedsCap computeds and the
// refund-limit, refund-max, refund-selected-total, refund-unit-price-* and refund-exceeds-cap hooks do not
// exist yet.
//
// Fixtures are pinned to no tax and no shipping, so the collected invoice's goods base equals its total
// (Order::maxRefundableAmount() caps by that base, not by collected_amount). The order has three lines
// (9 x 100.00, 1 x 0.01, 1 x 99.99 = 1000.00) so every boundary around 400.00 is reachable with whole units.
// Every actor is a non-Super-Admin; probes work on RENDERED html by data-test hook.

use App\Actions\Orders\RecordRefund;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Refund;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\FakesPdf;
use Tests\Support\Invoices\InvoicesPanel;
use Tests\Support\Invoices\Regenerating;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    FakesPdf::fake();
});

/**
 * The tag-stripped text of a hook, up to the next data-test hook (so a neighbouring figure never leaks in).
 */
function refundLimitText(string $html, string $hook): string
{
    $start = strpos($html, 'data-test="'.$hook.'"');

    if ($start === false) {
        return '';
    }

    $next = strpos($html, 'data-test="', $start + 10);
    $chunk = substr($html, $start, ($next === false ? strlen($html) : $next) - $start);

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags('<x '.$chunk), ENT_QUOTES)));
}

/**
 * A Processing order of 1000.00 in three lines whose only invoice, of 400.00, is collected: PartiallyPaid, maximum 400.00.
 *
 * @return array{0: Order, 1: string, 2: string, 3: string} the order and the three line ids
 */
function refundLimitOrder(): array
{
    $order = Correcting::order(
        [['Plates', 'PL-1', 9, '100.00'], ['Fee', 'FE-1', 1, '0.01'], ['Mug', 'MG-1', 1, '99.99']],
        null,
        '0.00',
        ['status' => OrderStatus::Processing],
    );
    Correcting::invoice($order, '400.00', true);
    $order = $order->fresh();

    return [$order, Correcting::line($order, 0)->id, Correcting::line($order, 1)->id, Correcting::line($order, 2)->id];
}

// ---------------------------------------------------------------------------------------------
// T-8 -- the maximum shown
// ---------------------------------------------------------------------------------------------

test('the refund modal shows the order maximum refundable amount and the unit price of each line (T-8, FD-5)', function () {
    [$order, $plates, $fee] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal');
    $html = $component->html();

    expect($order->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($order->maxRefundableAmount())->toBe('400.00')
        ->and(OrdersUi::present($html, 'refund-limit'))->toBeTrue()
        ->and(refundLimitText($html, 'refund-max'))->toContain('€ 400.00')
        ->and(refundLimitText($html, 'refund-selected-total'))->toContain('€ 0.00')
        ->and(refundLimitText($html, 'refund-unit-price-'.$plates))->toContain('€ 100.00')
        ->and(refundLimitText($html, 'refund-unit-price-'.$fee))->toContain('€ 0.01')
        ->and(OrdersUi::present($html, 'refund-exceeds-cap'))->toBeFalse();
});

test('the maximum equals Order::maxRefundableAmount() for Paid, PartiallyPaid and PartiallyRefunded orders (T-8)', function (string $state) {
    if ($state === 'PartiallyPaid') {
        [$order] = refundLimitOrder();
    } else {
        $order = Correcting::order(null, null, '0.00', ['status' => OrderStatus::Processing]);
        Correcting::invoice($order, '1000.00', true);
        $order = $order->fresh();

        if ($state === 'PartiallyRefunded') {
            Correcting::refunder();
            $order = Correcting::refund($order, 2);
        }
    }

    $expected = [
        'Paid' => PaymentStatus::Paid,
        'PartiallyPaid' => PaymentStatus::PartiallyPaid,
        'PartiallyRefunded' => PaymentStatus::PartiallyRefunded,
    ][$state];
    InvoicesPanel::actor(['orders.refund']);

    $html = InvoicesPanel::open($order)->call('openRefundModal')->html();

    expect($order->fresh()->payment_status)->toBe($expected)
        ->and(refundLimitText($html, 'refund-max'))->toContain('€ '.$order->fresh()->maxRefundableAmount());
})->with(['Paid', 'PartiallyPaid', 'PartiallyRefunded']);

test('a not refundable order has no refund control and a forced openRefundModal opens nothing (T-8)', function (PaymentStatus $payment) {
    $order = Correcting::order(null, null, '0.00', ['status' => OrderStatus::Processing, 'payment_status' => $payment]);
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal');

    $component->assertSet('showRefundModal', false);
    expect(OrdersUi::present($component->html(), 'record-refund'))->toBeFalse()
        ->and(OrdersUi::present($component->html(), 'refund-limit'))->toBeFalse();
})->with([
    'PendingPayment' => [PaymentStatus::PendingPayment],
    'Refunded' => [PaymentStatus::Refunded],
]);

// ---------------------------------------------------------------------------------------------
// T-9 -- the running total and the disabled confirm
// ---------------------------------------------------------------------------------------------

test('units worth 500.00 over a cap of 400.00 show the total, the reduce callout and a disabled confirm (T-9, FD-7)', function () {
    [$order, $plates] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal');
    expect(OrdersUi::enabled($component->html(), 'refund-confirm'))->toBeTrue();

    $component->set("refundQuantities.{$plates}", 5);
    $html = $component->html();

    expect($component->instance()->selectedRefundTotal)->toBe('500.00')
        ->and($component->instance()->refundCap)->toBe('400.00')
        ->and($component->instance()->refundExceedsCap)->toBeTrue()
        ->and(refundLimitText($html, 'refund-selected-total'))->toContain('€ 500.00')
        ->and(refundLimitText($html, 'refund-max'))->toContain('€ 400.00')
        ->and(OrdersUi::present($html, 'refund-exceeds-cap'))->toBeTrue()
        ->and(refundLimitText($html, 'refund-exceeds-cap'))->toContain('400.00')
        ->and(OrdersUi::disabled($html, 'refund-confirm'))->toBeTrue();
});

test('exactly 400.00 keeps confirm enabled, 400.01 disables it and reducing the units re-enables it (T-9 boundary)', function () {
    [$order, $plates, $fee] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal')->set("refundQuantities.{$plates}", 4);
    $html = $component->html();

    expect($component->instance()->selectedRefundTotal)->toBe('400.00')
        ->and($component->instance()->refundExceedsCap)->toBeFalse()
        ->and(OrdersUi::enabled($html, 'refund-confirm'))->toBeTrue()
        ->and(OrdersUi::present($html, 'refund-exceeds-cap'))->toBeFalse();

    $component->set("refundQuantities.{$fee}", 1);
    $html = $component->html();

    expect($component->instance()->selectedRefundTotal)->toBe('400.01')
        ->and($component->instance()->refundExceedsCap)->toBeTrue()
        ->and(OrdersUi::disabled($html, 'refund-confirm'))->toBeTrue()
        ->and(OrdersUi::present($html, 'refund-exceeds-cap'))->toBeTrue();

    $component->set("refundQuantities.{$fee}", 0);

    expect(OrdersUi::enabled($component->html(), 'refund-confirm'))->toBeTrue();
});

test('an in-cap selection is recorded and the order shows the refund (T-9)', function () {
    [$order, $plates] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal')->set("refundQuantities.{$plates}", 4)->call('recordRefund');

    $component->assertHasNoErrors()->assertSet('showRefundModal', false);
    expect((string) $order->fresh()->refunded_amount)->toBe('400.00');
});

// ---------------------------------------------------------------------------------------------
// T-10 -- a forged submission above the cap
// ---------------------------------------------------------------------------------------------

test('a forged recordRefund above the cap shows the action message in the refund error and writes nothing (T-10, FD-6)', function () {
    [$order, $plates] = refundLimitOrder();
    $actor = InvoicesPanel::actor(['orders.refund']);
    $before = Collecting::snapshot($order);

    // The action itself refuses on `items` (the modal maps any validation error into `refund`).
    $actionErrors = Collecting::errors(fn () => app(RecordRefund::class)($order->fresh(), [$plates => 5], null, []));

    expect(array_keys($actionErrors))->toBe(['items'])
        ->and($actionErrors['items'][0])->toContain('400.00');

    $component = InvoicesPanel::open($order)->call('openRefundModal')->set("refundQuantities.{$plates}", 5)->call('recordRefund');

    $component->assertHasErrors(['refund']);
    $message = $component->errors()->first('refund');

    expect($message)->toBe($actionErrors['items'][0])
        ->and($component->html())->toContain(e($message))
        ->and(Refund::query()->count())->toBe(0)
        ->and(Collecting::snapshot($order))->toBe($before)
        ->and($actor->can('orders.refund'))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// T-11 -- cap 0.00
// ---------------------------------------------------------------------------------------------

test('a PartiallyPaid order with nothing collected shows a maximum of 0.00 and disables confirm for any selection (T-11, U-11)', function () {
    [$order, $plates] = refundLimitOrder();
    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $invoice->forceFill(['collected_at' => null, 'collection_type' => null, 'collection_payment_method_id' => null])->save();
    $order->forceFill(['payment_status' => PaymentStatus::PartiallyPaid, 'collected_amount' => '0.00'])->save();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order->fresh())->call('openRefundModal');
    $component->assertSet('showRefundModal', true);

    expect($order->fresh()->maxRefundableAmount())->toBe('0.00')
        ->and(refundLimitText($component->html(), 'refund-max'))->toContain('€ 0.00');

    $component->set("refundQuantities.{$plates}", 1);

    expect($component->instance()->refundExceedsCap)->toBeTrue()
        ->and(OrdersUi::disabled($component->html(), 'refund-confirm'))->toBeTrue()
        ->and(OrdersUi::present($component->html(), 'refund-exceeds-cap'))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// T-12 -- tampered quantities
// ---------------------------------------------------------------------------------------------

test('tampered quantities are clamped in the running total (T-12, FD-7)', function (mixed $tampered, string $expectedTotal) {
    [$order, $plates] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal')->set("refundQuantities.{$plates}", $tampered);

    expect($component->instance()->selectedRefundTotal)->toBe($expectedTotal);
})->with([
    'negative' => [-3, '0.00'],
    'above outstanding (9 units)' => [99, '900.00'],
    'non-numeric' => ['abc', '0.00'],
    'decimal string' => ['2.9', '200.00'],
    'integer overflow string (F-1)' => ['99999999999999999999', '0.00'],
    'exponent overflow string (F-1)' => ['1e999', '0.00'],
    'float overflow (F-1)' => [1e20, '0.00'],
]);

test('tampered quantities are refused by the action and write nothing (T-12)', function (mixed $tampered) {
    [$order, $plates] = refundLimitOrder();
    InvoicesPanel::actor(['orders.refund']);
    $before = Collecting::snapshot($order);

    $component = InvoicesPanel::open($order)->call('openRefundModal')->set("refundQuantities.{$plates}", $tampered)->call('recordRefund');

    $component->assertHasErrors(['refund']);
    expect(Refund::query()->count())->toBe(0)
        ->and(Collecting::snapshot($order))->toBe($before)
        ->and($order->fresh()->items->sum('refunded_quantity'))->toBe(0);
})->with([
    'negative' => [-3],
    'above outstanding' => [99],
    'non-numeric' => ['abc'],
    'integer overflow string (F-1)' => ['99999999999999999999'],
    'exponent overflow string (F-1)' => ['1e999'],
]);
