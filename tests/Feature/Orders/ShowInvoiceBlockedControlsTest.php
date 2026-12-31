<?php

// Story 0109c (T-6, T-7) -- the money actions stay visible but disabled, each with its reason: refund while the
// invoices are out of date, cancel while an invoice is collected. Permission is checked before the reason
// (a viewer who may not refund is told "not allowed", never "regenerate first"). Phase 3 red step: the refund
// and cancel reason tooltips do not exist yet; the send/collect/undo and Mark-as-paid cases pin behaviour 0109b
// and 0106a already ship and are expected to pass today.
//
// Every actor is a non-Super-Admin. Probes work on RENDERED html by data-test hook.

use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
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
 * The tooltip that follows a hook (up to the end of its ui-tooltip wrapper), or '' when the hook is not wrapped.
 */
function blockedUiTooltip(string $html, string $hook): string
{
    $start = strpos($html, 'data-test="'.$hook.'"');

    if ($start === false) {
        return '';
    }

    $end = strpos($html, '</ui-tooltip>', $start);

    return $end === false ? '' : substr($html, $start, $end - $start);
}

/**
 * A partially paid, refundable order whose invoices are out of date: 600.00 collected, 400.00 not, edited to 800.00.
 *
 * @return array{0: Order, 1: Invoice, 2: Invoice}
 */
function blockedUiOutOfDate(): array
{
    return Regenerating::workedExample();
}

/**
 * A Processing order of 1000.00 whose only invoice is collected (nothing out of date).
 */
function blockedUiCollectedOrder(OrderStatus $status = OrderStatus::Processing): Order
{
    $order = Correcting::order(null, null, '0.00', ['status' => $status]);
    Correcting::invoice($order, '1000.00', true);

    return $order->fresh();
}

// ---------------------------------------------------------------------------------------------
// T-6 -- refund while out of date
// ---------------------------------------------------------------------------------------------

test('an out-of-date refundable order shows the refund button present and disabled with the regenerate reason (T-6, FD-4, FD-8)', function () {
    [$order] = blockedUiOutOfDate();
    InvoicesPanel::actor(['orders.refund']);

    $html = InvoicesPanel::open($order)->html();

    expect($order->isRefundable())->toBeTrue()
        ->and(OrdersUi::present($html, 'record-refund'))->toBeTrue()
        ->and(OrdersUi::disabled($html, 'record-refund'))->toBeTrue()
        ->and(blockedUiTooltip($html, 'record-refund'))->toContain(e(__('invoices.errors.out_of_date')))
        ->and(blockedUiTooltip($html, 'record-refund'))->not->toContain(e(__('orders.detail.action_not_allowed')));
});

test('without orders.refund the generic not-allowed tooltip wins over the out-of-date reason (T-6)', function () {
    [$order] = blockedUiOutOfDate();
    InvoicesPanel::actor(['orders.edit']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::disabled($html, 'record-refund'))->toBeTrue()
        ->and(blockedUiTooltip($html, 'record-refund'))->toContain(e(__('orders.detail.action_not_allowed')))
        ->and(blockedUiTooltip($html, 'record-refund'))->not->toContain(e(__('invoices.errors.out_of_date')));
});

test('a current refundable order keeps the refund button enabled (T-6)', function () {
    $order = blockedUiCollectedOrder();
    InvoicesPanel::actor(['orders.refund']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::enabled($html, 'record-refund'))->toBeTrue();
});

test('a forced openRefundModal on an out-of-date order opens no modal (T-6)', function () {
    [$order] = blockedUiOutOfDate();
    InvoicesPanel::actor(['orders.refund']);

    $component = InvoicesPanel::open($order)->call('openRefundModal');

    $component->assertSet('showRefundModal', false);
    expect(OrdersUi::present($component->html(), 'refund-modal'))->toBeFalse();
});

test('send, collect and undo stay disabled with the same out-of-date reason on the panel and Mark as paid is absent (T-6)', function () {
    [$order, $collected, $open] = blockedUiOutOfDate();
    InvoicesPanel::actor(['orders.edit', 'invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect']);

    $html = InvoicesPanel::open($order)->html();
    $reason = e(__('invoices.errors.out_of_date'));

    expect(OrdersUi::disabled($html, 'send-invoice-'.$open->id))->toBeTrue()
        ->and(blockedUiTooltip($html, 'send-invoice-'.$open->id))->toContain($reason)
        ->and(OrdersUi::disabled($html, 'collect-invoice-'.$open->id))->toBeTrue()
        ->and(blockedUiTooltip($html, 'collect-invoice-'.$open->id))->toContain($reason)
        ->and(OrdersUi::disabled($html, 'undo-invoice-'.$collected->id))->toBeTrue()
        ->and(blockedUiTooltip($html, 'undo-invoice-'.$collected->id))->toContain($reason)
        ->and(OrdersUi::present($html, 'mark-as-paid'))->toBeFalse();
});

// ---------------------------------------------------------------------------------------------
// T-7 -- cancel with a collected invoice
// ---------------------------------------------------------------------------------------------

test('a cancellable order with a collected invoice shows the cancel button disabled with the collected-invoice reason (T-7, FD-4)', function (OrderStatus $status) {
    $order = blockedUiCollectedOrder($status);
    InvoicesPanel::actor(['orders.edit', 'orders.refund']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect($component->instance()->canCancel)->toBeTrue()
        ->and(InvoicesPanel::invoicing($component)['cancel']['blockedReasonKey'])->toBe('orders.cancellation.collected_invoices')
        ->and(OrdersUi::disabled($html, 'cancel-order'))->toBeTrue()
        ->and(blockedUiTooltip($html, 'cancel-order'))->toContain(e(__('orders.cancellation.collected_invoices')))
        ->and(blockedUiTooltip($html, 'cancel-order'))->not->toContain(e(__('orders.detail.action_not_allowed')));
})->with([
    'Pending' => [OrderStatus::Pending],
    'Processing' => [OrderStatus::Processing],
]);

test('without orders.edit the cancel button shows the generic not-allowed tooltip, not the refund hint (T-7)', function () {
    $order = blockedUiCollectedOrder();
    InvoicesPanel::actor(['orders.refund']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::disabled($html, 'cancel-order'))->toBeTrue()
        ->and(blockedUiTooltip($html, 'cancel-order'))->toContain(e(__('orders.detail.action_not_allowed')))
        ->and(blockedUiTooltip($html, 'cancel-order'))->not->toContain(e(__('orders.cancellation.collected_invoices')));
});

test('a Shipped order with a collected invoice shows the generic not-allowed tooltip even for a full holder (T-7)', function () {
    $order = blockedUiCollectedOrder(OrderStatus::Shipped);
    InvoicesPanel::actor(['orders.edit', 'orders.refund']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect($component->instance()->canCancel)->toBeFalse()
        ->and(InvoicesPanel::invoicing($component)['cancel']['blockedReasonKey'])->toBe('orders.cancellation.collected_invoices')
        ->and(OrdersUi::disabled($html, 'cancel-order'))->toBeTrue()
        ->and(blockedUiTooltip($html, 'cancel-order'))->toContain(e(__('orders.detail.action_not_allowed')))
        ->and(blockedUiTooltip($html, 'cancel-order'))->not->toContain(e(__('orders.cancellation.collected_invoices')));
});

test('forcing confirmCancel then cancelOrder on a collected invoice puts the reason in the cancel error and changes nothing (T-7)', function () {
    $order = blockedUiCollectedOrder();
    InvoicesPanel::actor(['orders.edit', 'orders.refund']);
    $before = Collecting::snapshot($order);

    $component = InvoicesPanel::open($order)->call('confirmCancel')->call('cancelOrder', false);

    $component->assertHasErrors(['cancel']);
    expect($component->errors()->first('cancel'))->toBe(__('orders.cancellation.collected_invoices'))
        ->and($order->fresh()->status)->toBe(OrderStatus::Processing)
        ->and(Collecting::snapshot($order))->toBe($before);
});

test('an out-of-date order with nothing collected keeps the cancel button enabled (T-7, U-12)', function () {
    $order = Correcting::order(null, null, '0.00', ['status' => OrderStatus::Processing]);
    Correcting::invoice($order, '1000.00');
    $order = Regenerating::edit($order, '800.00');
    InvoicesPanel::actor(['orders.edit', 'orders.refund']);

    $component = InvoicesPanel::open($order);

    expect($order->isInvoiceOutOfDate())->toBeTrue()
        ->and(InvoicesPanel::invoicing($component)['cancel']['blockedReasonKey'])->toBeNull()
        ->and(OrdersUi::enabled($component->html(), 'cancel-order'))->toBeTrue();
});
