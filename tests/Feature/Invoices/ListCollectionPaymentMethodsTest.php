<?php

// Story 0109b (T-12) -- App\Actions\Invoices\ListCollectionPaymentMethods: the payment methods the collect
// dialogs offer. Phase 3 red step: the class does not exist yet.
//
// The class-level check (`authorize('collect', Invoice::class)`) must work for a NON-Super-Admin holder of
// invoices.collect: before the policy widening it threw ArgumentCountError for everyone but the Super Admin
// (whose Gate::before bypass hid it), so every actor here is a plain permission holder.

use App\Actions\Invoices\ListCollectionPaymentMethods;
use App\Enums\OrderPaymentType;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
});

/**
 * Sign in a user holding exactly the given permissions.
 */
function listMethodsActor(string ...$permissions): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    test()->actingAs($user);

    return $user;
}

test('every payment method is listed with its id, translated name, code and default type (T-12)', function () {
    $method = PaymentMethod::factory()->create();
    listMethodsActor('invoices.collect');

    $rows = app(ListCollectionPaymentMethods::class)();

    expect($rows)->toBe([[
        'id' => $method->id,
        'name' => $method->code->label(),
        'code' => 'bank_transfer',
        'defaultType' => OrderPaymentType::Transfer,
    ]]);
});

test('the list is exactly the payment_methods table: no active filter exists yet, so none is applied (T-12)', function () {
    PaymentMethod::factory()->create();
    listMethodsActor('invoices.collect');

    $ids = array_column(app(ListCollectionPaymentMethods::class)(), 'id');

    expect($ids)->toEqualCanonicalizing(PaymentMethod::query()->pluck('id')->all())
        ->and($ids)->not->toBeEmpty();
});

test('an empty catalog gives an empty list (T-12)', function () {
    listMethodsActor('invoices.collect');

    expect(app(ListCollectionPaymentMethods::class)())->toBe([]);
});

test('the name follows the active locale (T-12)', function () {
    PaymentMethod::factory()->create();
    listMethodsActor('invoices.collect');
    app()->setLocale('es');

    expect(app(ListCollectionPaymentMethods::class)()[0]['name'])->toBe(__('payment-methods.names.bank_transfer', [], 'es'));
});

test('a non-Super-Admin holder of invoices.collect, and nobody else with that permission only, is allowed without an error (T-12)', function () {
    PaymentMethod::factory()->create();
    $holder = listMethodsActor('invoices.collect');

    expect($holder->hasRole('Super Admin'))->toBeFalse()
        ->and(fn () => app(ListCollectionPaymentMethods::class)())->not->toThrow(Throwable::class);
});

test('a Super Admin may list the methods too (T-12)', function () {
    PaymentMethod::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $this->actingAs($admin);

    expect(app(ListCollectionPaymentMethods::class)())->toHaveCount(1);
});

test('a user without invoices.collect is refused with one logged refusal, whatever else they may do with invoices (T-12)', function (array $permissions) {
    PaymentMethod::factory()->create();
    $actor = listMethodsActor(...$permissions);
    Log::spy();

    expect(fn () => app(ListCollectionPaymentMethods::class)())->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'collect')
        ->once();
})->with([
    'no permission' => [[]],
    'every other invoice permission' => [['invoices.view', 'invoices.create', 'invoices.send']],
    'orders.edit' => [['orders.view', 'orders.edit']],
]);

test('a guest is refused (T-12)', function () {
    PaymentMethod::factory()->create();

    expect(fn () => app(ListCollectionPaymentMethods::class)())->toThrow(AuthorizationException::class);
});
