<?php

// Story 0106 (T-9, T-31, T-32, FD-7, FD-13) -- the payment-status / order-status matrix with the new
// "Partially paid" status, its effect on TransitionOrderStatus, and (rewritten in place by story 0106a, T-32) the pin
// that the shortcut now marks a partially paid order with debt as paid.

use App\Actions\Orders\TransitionOrderStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
});

/**
 * The matrix as it was before story 0106, frozen: the allowed order statuses of the four existing
 * payment states. A change to any of them must be a deliberate edit of this test.
 *
 * @return array<string, list<OrderStatus>>
 */
function frozenPaymentMatrix(): array
{
    return [
        'pending_payment' => [OrderStatus::Pending, OrderStatus::Cancelled],
        'paid' => OrderStatus::cases(),
        'refunded' => [OrderStatus::Cancelled],
        'partially_refunded' => [OrderStatus::Pending, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered],
        'partially_paid' => [OrderStatus::Pending],
    ];
}

// T-9
test('PaymentStatus::PartiallyPaid exists with its backing value (T-9)', function () {
    expect(PaymentStatus::tryFrom('partially_paid'))->toBe(PaymentStatus::PartiallyPaid)
        ->and(PaymentStatus::cases())->toHaveCount(5);
});

test('every payment status x order status combination follows the matrix; PartiallyPaid allows Pending only (T-9)', function (string $payment, OrderStatus $status) {
    $allowed = in_array($status, frozenPaymentMatrix()[$payment], true);

    expect(PaymentStatus::from($payment)->allowsOrderStatus($status))->toBe($allowed);
})->with(function () {
    foreach (['pending_payment', 'paid', 'refunded', 'partially_refunded', 'partially_paid'] as $payment) {
        foreach (OrderStatus::cases() as $status) {
            yield "{$payment} x {$status->value}" => [$payment, $status];
        }
    }
});

test('the frozen matrix covers every payment status (T-9)', function () {
    expect(array_keys(frozenPaymentMatrix()))->toEqualCanonicalizing(array_map(fn (PaymentStatus $case): string => $case->value, PaymentStatus::cases()));
});

// T-31
test('TransitionOrderStatus on a partially paid order accepts Pending only, whatever the target (T-31)', function (OrderStatus $from, OrderStatus $target, bool $accepted) {
    $editor = User::factory()->create();
    $editor->givePermissionTo('orders.edit');
    $this->actingAs($editor);
    $order = Order::factory()->partiallyPaid()->create(['status' => $from]);

    if ($accepted) {
        app(TransitionOrderStatus::class)($order, $target, true);

        expect($order->fresh()->status)->toBe($target);

        return;
    }

    expect(fn () => app(TransitionOrderStatus::class)($order, $target, true))->toThrow(ValidationException::class)
        ->and($order->fresh()->status)->toBe($from);
})->with([
    'Pending -> Processing' => [OrderStatus::Pending, OrderStatus::Processing, false],
    'Pending -> Shipped' => [OrderStatus::Pending, OrderStatus::Shipped, false],
    'Pending -> Delivered' => [OrderStatus::Pending, OrderStatus::Delivered, false],
    'Pending -> Cancelled' => [OrderStatus::Pending, OrderStatus::Cancelled, false],
    'Processing -> Pending' => [OrderStatus::Processing, OrderStatus::Pending, true],
    'Processing -> Shipped' => [OrderStatus::Processing, OrderStatus::Shipped, false],
    'Processing -> Delivered' => [OrderStatus::Processing, OrderStatus::Delivered, false],
    'Processing -> Cancelled' => [OrderStatus::Processing, OrderStatus::Cancelled, false],
]);

test('the refusal of a move from a partially paid order is the payment-state refusal on status (T-31)', function () {
    $editor = User::factory()->create();
    $editor->givePermissionTo('orders.edit');
    $this->actingAs($editor);
    $order = Order::factory()->partiallyPaid()->create(['status' => OrderStatus::Pending]);

    try {
        app(TransitionOrderStatus::class)($order, OrderStatus::Processing);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['status'])->toBe([__('orders.transitions.payment_state_blocked')]);
    }
});

// T-32
test('MarkOrderAsPaid now marks a partially paid order with debt as paid, collecting its uncollected invoices; story 0106a replaces the 0106 pin that it was refused (T-32)', function () {
    Shortcut::prepare();
    Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation(4);

    expect($order->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($order->debt())->toBe('400.00');

    Shortcut::run($order);

    $fresh = $order->fresh();
    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->collected_amount)->toBe('1000.00')
        ->and($fresh->debt())->toBe('0.00')
        ->and($fresh->invoices()->whereNull('collected_at')->count())->toBe(0)
        ->and($fresh->payment()->exists())->toBeFalse();
});

test('isAwaitingPayment is true for pending payment and partially paid, false once cancelled (FD-8)', function (string $payment, OrderStatus $status, bool $expected) {
    $order = Order::factory()->create(['payment_status' => PaymentStatus::from($payment), 'status' => $status]);

    expect($order->isAwaitingPayment())->toBe($expected);
})->with([
    'pending payment' => ['pending_payment', OrderStatus::Pending, true],
    'partially paid' => ['partially_paid', OrderStatus::Pending, true],
    'partially paid but cancelled' => ['partially_paid', OrderStatus::Cancelled, false],
    'paid' => ['paid', OrderStatus::Pending, false],
    'refunded' => ['refunded', OrderStatus::Pending, false],
]);

test('a partially paid order is refundable and a partially refunded one is cancellable only with nothing collected (0107, U-11, U-12)', function () {
    $partiallyPaid = Order::factory()->partiallyPaid()->create(['status' => OrderStatus::Pending]);
    $partiallyRefundedCollected = Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::PartiallyRefunded, 'collected_amount' => '50.00']);
    $partiallyRefundedEmpty = Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::PartiallyRefunded, 'collected_amount' => '0.00']);

    expect($partiallyPaid->isRefundable())->toBeTrue()
        ->and($partiallyRefundedCollected->isManuallyCancellable())->toBeFalse()
        ->and($partiallyRefundedEmpty->isManuallyCancellable())->toBeTrue()
        ->and($partiallyPaid->isManuallyCancellable())->toBeTrue();
});
