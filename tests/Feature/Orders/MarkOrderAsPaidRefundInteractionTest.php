<?php

use App\Actions\Orders\CancelOrder;
use App\Actions\Orders\MarkOrderAsPaid;
use App\Actions\Orders\RecordRefund;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

// Story 0084 reworked by story 0106a. The REAL RecordRefund and CancelOrder are used (never mocked) -- this file is the
// proof that marking as paid (through invoices now) is what unlocks refunds on real orders, and that the refund states
// it leaves behind are refused by the shortcut (FD-5) with the most specific reason (cancelled first, B-4 / N-9).

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();

    Shortcut::actor('orders.edit', 'orders.refund', 'invoices.collect', 'invoices.create');
});

function markPaidRefundRun(Order $order): Order
{
    $method = PaymentMethod::query()->first() ?? PaymentMethod::factory()->create();

    return app(MarkOrderAsPaid::class)($order, $method, OrderPaymentType::Transfer);
}

function markPaidRefundCollectedInvoiceCount(Order $order): int
{
    return DB::table('invoices')->where('order_id', $order->id)->whereNotNull('collected_at')->count();
}

/**
 * A pending-payment order with one line item of quantity 2.
 */
function markPaidRefundOrder(): Order
{
    $order = Invoicing::order([['Ceramic mug', 'MUG-1', 2, '10.00']], null);
    $product = Product::factory()->create(['price' => '10.00']);
    OrderItem::query()->where('order_id', $order->id)->update(['product_id' => $product->id]);

    return $order->fresh();
}

test('regression guard for the story premise: RecordRefund refuses an order that is still pending payment', function () {
    $order = markPaidRefundOrder();
    $item = $order->items()->firstOrFail();

    expect(fn () => app(RecordRefund::class)($order, [$item->id => 1]))->toThrow(ValidationException::class);
});

test('marking an order as paid makes a partial refund acceptable', function () {
    $order = markPaidRefundOrder();
    $item = $order->items()->firstOrFail();

    markPaidRefundRun($order);
    $result = app(RecordRefund::class)($order->fresh(), [$item->id => 1]);

    expect($result->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(markPaidRefundCollectedInvoiceCount($order))->toBe(1);
});

test('mark, then fully refund (which auto-cancels), then mark again is refused as cancelled, not already paid (B-4, N-9)', function () {
    $order = markPaidRefundOrder();
    $item = $order->items()->firstOrFail();

    markPaidRefundRun($order);
    app(RecordRefund::class)($order->fresh(), [$item->id => 2]);
    $settled = $order->fresh();

    expect($settled->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($settled->status)->toBe(OrderStatus::Cancelled)
        ->and(markPaidRefundCollectedInvoiceCount($order))->toBe(1);

    try {
        markPaidRefundRun($settled);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.cancelled_blocked')]);
    }

    expect(markPaidRefundCollectedInvoiceCount($order))->toBe(1);
});

test('mark, then a partial refund leaves a stored refund state that the shortcut refuses as refunded-blocked, even if something were still owed (FD-5)', function () {
    $order = markPaidRefundOrder();
    $item = $order->items()->firstOrFail();

    markPaidRefundRun($order);
    app(RecordRefund::class)($order->fresh(), [$item->id => 1]);
    $settled = $order->fresh();

    expect($settled->payment_status)->toBe(PaymentStatus::PartiallyRefunded);

    try {
        markPaidRefundRun($settled);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.refunded_blocked')]);
    }

    expect(markPaidRefundCollectedInvoiceCount($order))->toBe(1);
});

test('cancelling a pending order and then marking it as paid is refused as cancelled', function () {
    $order = markPaidRefundOrder();

    app(CancelOrder::class)($order);

    try {
        markPaidRefundRun($order->fresh());
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.cancelled_blocked')]);
    }

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
        ->and(markPaidRefundCollectedInvoiceCount($order))->toBe(0);
});
