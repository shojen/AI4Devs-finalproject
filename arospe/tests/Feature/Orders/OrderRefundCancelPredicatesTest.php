<?php

// Story 0107 (T-32, FD-8, U-11, U-12) -- the two order predicates over every payment and order status, with collected 0.00
// and above: `isRefundable()` now admits "Partially paid"; `isManuallyCancellable()` lifts its "Partially refunded" block
// when nothing is collected, and still refuses Shipped, Delivered and Cancelled orders.

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;

test('isRefundable follows the payment status alone: Paid, Partially refunded and Partially paid (T-32, U-11)', function (PaymentStatus $paymentStatus, bool $expected) {
    foreach (OrderStatus::cases() as $status) {
        foreach (['0.00', '250.00'] as $collected) {
            $order = Order::factory()->make(['status' => $status, 'payment_status' => $paymentStatus, 'collected_amount' => $collected]);

            expect($order->isRefundable())->toBe($expected, "{$paymentStatus->value} / {$status->value} / {$collected}");
        }
    }
})->with(function () {
    foreach (PaymentStatus::cases() as $paymentStatus) {
        yield $paymentStatus->value => [$paymentStatus, in_array($paymentStatus, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::PartiallyPaid], true)];
    }
});

test('isManuallyCancellable is the old rule except that Partially refunded is allowed when nothing is collected (T-32, U-12)', function () {
    foreach (OrderStatus::cases() as $status) {
        foreach (PaymentStatus::cases() as $paymentStatus) {
            foreach (['0.00', '250.00'] as $collected) {
                $order = Order::factory()->make(['status' => $status, 'payment_status' => $paymentStatus, 'collected_amount' => $collected]);

                $expected = in_array($status, [OrderStatus::Pending, OrderStatus::Processing], true)
                    && ($paymentStatus !== PaymentStatus::PartiallyRefunded || $collected === '0.00');

                expect($order->isManuallyCancellable())->toBe($expected, "{$status->value} / {$paymentStatus->value} / {$collected}");
            }
        }
    }
});
