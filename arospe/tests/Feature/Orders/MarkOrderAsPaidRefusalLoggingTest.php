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
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

// Story 0084 (D-1 step 1) reworked by story 0106a (FD-2): the action calls LogRefusedPrivilegedAttempt::authorize() with an
// EXPLICIT targetType/targetId (the resolver only auto-resolves User/Role), so the target_type/target_id assertions
// below are on VALUES -- both would be null if the explicit arguments were forgotten. Story 0106a adds a second logged
// refusal: `create` on an Invoice, for an actor who may mark but not issue, when an invoice must be issued.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

function markPaidLogRun(Order $order): Order
{
    $method = PaymentMethod::query()->first() ?? PaymentMethod::factory()->create();

    return app(MarkOrderAsPaid::class)($order, $method, OrderPaymentType::Transfer);
}

test('a refused mark logs "Privileged action refused" once, with ability markPaid and the order as the target', function () {
    Log::spy();
    $actor = User::factory()->create();
    $actor->givePermissionTo('orders.view');
    test()->actingAs($actor);
    $order = Invoicing::order()->fresh();

    try {
        markPaidLogRun($order);
    } catch (AuthorizationException) {
        //
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === $actor->id
            && $context['ability'] === 'markPaid'
            && $context['target_type'] === 'order'
            && $context['target_id'] === $order->id)
        ->once();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment);
});

test('a guest\'s refused mark is logged against the order with a null actor', function () {
    Log::spy();
    $order = Invoicing::order()->fresh();

    try {
        markPaidLogRun($order);
    } catch (AuthorizationException) {
        //
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === null
            && $context['ability'] === 'markPaid'
            && $context['target_type'] === 'order'
            && $context['target_id'] === $order->id)
        ->once();
});

test('a successful mark logs nothing', function () {
    Log::spy();
    Shortcut::actor('orders.edit', 'invoices.collect', 'invoices.create');

    markPaidLogRun(Invoicing::order()->fresh());

    Log::shouldNotHaveReceived('warning');
});

test('no state refusal logs, because a state refusal is not a privilege attempt', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    Log::spy();
    Shortcut::actor('orders.edit', 'invoices.collect', 'invoices.create');
    $order = Invoicing::order(overrides: ['payment_status' => $paymentStatus, 'status' => $status])->fresh();

    expect(fn () => markPaidLogRun($order))->toThrow(ValidationException::class);

    Log::shouldNotHaveReceived('warning');
})->with([
    'already paid' => [PaymentStatus::Paid, OrderStatus::Pending],
    'cancelled' => [PaymentStatus::PendingPayment, OrderStatus::Cancelled],
    'stored refund state' => [PaymentStatus::PartiallyRefunded, OrderStatus::Pending],
]);

test('an out-of-date order refusal does not log either', function () {
    Log::spy();
    Shortcut::actor('orders.edit', 'invoices.collect', 'invoices.create');
    $order = Shortcut::situation(9);

    expect(fn () => markPaidLogRun($order))->toThrow(ValidationException::class);

    Log::shouldNotHaveReceived('warning');
});

test('an actor holding orders.edit but not invoices.collect is refused and logged against the order with ability markPaid', function () {
    Log::spy();
    $actor = Shortcut::actor('orders.edit', 'invoices.create');
    $order = Invoicing::order()->fresh();

    expect(fn () => markPaidLogRun($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === $actor->id
            && $context['ability'] === 'markPaid'
            && $context['target_type'] === 'order'
            && $context['target_id'] === $order->id)
        ->once();
});

test('an actor who may mark but not create invoices is refused and logged once with ability create on an invoice when an invoice must be issued (FD-2)', function () {
    Log::spy();
    $actor = Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Invoicing::order()->fresh();

    expect(fn () => markPaidLogRun($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === $actor->id
            && $context['ability'] === 'create'
            && $context['target_type'] === 'invoice')
        ->once();
});
