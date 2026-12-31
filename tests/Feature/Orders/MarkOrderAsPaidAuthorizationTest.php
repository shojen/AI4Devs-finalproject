<?php

use App\Actions\Orders\MarkOrderAsPaid;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

// Story 0084 (D-2) reworked by story 0106a (FD-2, Q-0106-3 (a)): `markPaid` is now `orders.edit` AND `invoices.collect`
// (no orders.refund requirement, still no state clause); `invoices.create` is checked by the action itself, and only
// when an invoice must be issued (see MarkOrderAsPaidGateTest). An `orders.edit`-only actor is refused.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

/**
 * @param  list<string>  $permissions
 */
function markPaidAuthActor(array $permissions): User
{
    $actor = User::factory()->create();
    if ($permissions !== []) {
        $actor->givePermissionTo($permissions);
    }
    test()->actingAs($actor);

    return $actor;
}

function markPaidAuthRun(Order $order): Order
{
    $method = PaymentMethod::query()->first() ?? PaymentMethod::factory()->create();

    return app(MarkOrderAsPaid::class)($order, $method, OrderPaymentType::Transfer);
}

function markPaidAuthInvoiceCount(Order $order): int
{
    return DB::table('invoices')->where('order_id', $order->id)->count();
}

function markPaidAuthOrder(PaymentStatus $paymentStatus = PaymentStatus::PendingPayment, OrderStatus $status = OrderStatus::Pending): Order
{
    return Invoicing::order(overrides: ['payment_status' => $paymentStatus, 'status' => $status])->fresh();
}

test('an actor holding none of these permissions, or only the wrong ones, is refused and the order does not change', function (array $permissions) {
    markPaidAuthActor($permissions);
    $order = markPaidAuthOrder();

    expect(fn () => markPaidAuthRun($order))->toThrow(AuthorizationException::class);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
        ->and(markPaidAuthInvoiceCount($order))->toBe(0);
})->with([
    'no permission at all' => [[]],
    'orders.view only' => [['orders.view']],
    'orders.create only' => [['orders.create']],
    'orders.delete only' => [['orders.delete']],
    'orders.refund only' => [['orders.refund']],
    'orders.edit only (story 0106a: invoices.collect is now required too)' => [['orders.edit']],
    'invoices.collect only' => [['invoices.collect']],
    'orders.edit and invoices.create (no collect)' => [['orders.edit', 'invoices.create']],
]);

test('an actor holding orders.edit, invoices.collect and invoices.create can mark an order as paid, with or without orders.refund', function (array $permissions) {
    markPaidAuthActor($permissions);
    $order = markPaidAuthOrder();

    markPaidAuthRun($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(markPaidAuthInvoiceCount($order))->toBe(1);
})->with([
    'no refund needed' => [['orders.edit', 'invoices.collect', 'invoices.create']],
    'with orders.refund' => [['orders.edit', 'invoices.collect', 'invoices.create', 'orders.refund']],
]);

test('a Super Admin can mark an order as paid', function () {
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('Super Admin');
    test()->actingAs($superAdmin);
    $order = markPaidAuthOrder();

    markPaidAuthRun($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(markPaidAuthInvoiceCount($order))->toBe(1);
});

test('a user holding the seeded Administrator role can mark an order as paid', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('Administrator');
    test()->actingAs($administrator);
    $order = markPaidAuthOrder();

    markPaidAuthRun($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(markPaidAuthInvoiceCount($order))->toBe(1);
});

test('a guest is refused', function () {
    $order = markPaidAuthOrder();

    expect(fn () => markPaidAuthRun($order))->toThrow(AuthorizationException::class);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
        ->and(markPaidAuthInvoiceCount($order))->toBe(0);
});

test('the markPaid ability has no state clause: an orders.edit + invoices.collect holder is allowed for paid, cancelled and pending orders alike', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    $actor = markPaidAuthActor(['orders.edit', 'invoices.collect']);
    $order = markPaidAuthOrder($paymentStatus, $status);

    expect(Gate::forUser($actor)->allows('markPaid', $order))->toBeTrue();
})->with([
    'paid' => [PaymentStatus::Paid, OrderStatus::Processing],
    'cancelled' => [PaymentStatus::PendingPayment, OrderStatus::Cancelled],
    'pending' => [PaymentStatus::PendingPayment, OrderStatus::Pending],
]);

test('the markPaid ability is denied to an actor missing either orders.edit or invoices.collect, whatever the order', function (array $permissions) {
    $actor = markPaidAuthActor($permissions);

    expect(Gate::forUser($actor)->allows('markPaid', markPaidAuthOrder()))->toBeFalse();
})->with([
    'view + refund' => [['orders.view', 'orders.refund']],
    'orders.edit only' => [['orders.edit']],
    'invoices.collect only' => [['invoices.collect']],
]);

test('an actor without orders.edit gets the identical AuthorizationException for every payment state, so nothing about the order leaks', function () {
    markPaidAuthActor(['orders.view']);

    $outcomes = [];
    foreach ([
        [PaymentStatus::Paid, OrderStatus::Pending],
        [PaymentStatus::PendingPayment, OrderStatus::Cancelled],
        [PaymentStatus::PendingPayment, OrderStatus::Pending],
        [PaymentStatus::Refunded, OrderStatus::Cancelled],
        [PaymentStatus::PartiallyRefunded, OrderStatus::Shipped],
    ] as [$paymentStatus, $status]) {
        $order = markPaidAuthOrder($paymentStatus, $status);

        try {
            markPaidAuthRun($order);
            $outcomes[] = 'no exception';
        } catch (Throwable $e) {
            $outcomes[] = $e::class.'|'.$e->getMessage();
        }
    }

    expect(DB::table('invoices')->count())->toBe(0)
        ->and($outcomes)->toHaveCount(5)
        ->and(array_unique($outcomes))->toHaveCount(1)
        ->and($outcomes[0])->toStartWith(AuthorizationException::class);
});
