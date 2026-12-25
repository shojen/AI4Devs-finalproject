<?php

// Story 0111 (T-19, T-24, T-25, T-26, T-30; FD-3, FD-4) -- both report actions authorize `viewReport`
// first (logged, target_type customer), then re-read the customer with the soft-delete-aware scope, then
// validate the range, then query. Phase 3 TDD red step: the actions and the ability do not exist yet.

use App\Models\Customer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Dashboard\DomainQueryLog;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
});

/**
 * @return array<string, array{0: string, 1: list<string>}>
 */
function refusedPermissionSets(): array
{
    $sets = [
        'customers.view only' => [['customers.view']],
        'orders.view only' => [['orders.view']],
        'neither' => [[]],
        'invoices.view only' => [['invoices.view']],
        'customers.view and invoices.view' => [['customers.view', 'invoices.view']],
    ];

    $rows = [];

    foreach (['summary', 'series'] as $action) {
        foreach ($sets as $name => [$permissions]) {
            $rows["{$name}, {$action}"] = [$action, $permissions];
        }
    }

    return $rows;
}

// T-24
it('refuses an actor missing either permission before any query and before range validation', function (string $action, array $permissions) {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '10.00');
    Report::manager($permissions);
    $invertedFrom = '2026-05-05';
    $invertedTo = '2026-05-01';

    $queries = DomainQueryLog::capture(function () use ($action, $customer, $invertedFrom, $invertedTo): void {
        expect(fn () => Report::run($action, $customer, $invertedFrom, $invertedTo))->toThrow(AuthorizationException::class);
    });

    expect(DomainQueryLog::total($queries))->toBe(0);
})->with(refusedPermissionSets());

it('serves an actor holding both permissions and logs no refusal', function (string $action) {
    Log::spy();
    $customer = Customer::factory()->create();
    Report::manager();

    expect(Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toBeArray();

    Log::shouldNotHaveReceived('warning');
})->with(['summary', 'series']);

it('serves a Super Admin through the gate bypass and logs no refusal', function (string $action) {
    Log::spy();
    $customer = Customer::factory()->create();
    Report::superAdmin();

    expect(Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toBeArray();

    Log::shouldNotHaveReceived('warning');
})->with(['summary', 'series']);

// T-25
it('logs one refusal naming the ability, the customer target and the customer id, and no figure', function (string $action, array $permissions) {
    Log::spy();
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '123.45');
    $actor = Report::manager($permissions);

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context) use ($actor, $customer): bool {
            return $message === 'Privileged action refused'
                && $context['actor_id'] === $actor->id
                && $context['ability'] === 'viewReport'
                && $context['target_type'] === 'customer'
                && $context['target_id'] === $customer->id
                && array_diff(array_keys($context), ['actor_id', 'ability', 'target_type', 'target_id']) === []
                && ! str_contains(json_encode($context), '123.45');
        })
        ->once();
})->with(refusedPermissionSets());

it('refuses and logs an unauthenticated call', function (string $action) {
    Log::spy();
    $customer = Customer::factory()->create();

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === null
            && $context['ability'] === 'viewReport'
            && $context['target_type'] === 'customer'
            && $context['target_id'] === $customer->id)
        ->once();
})->with(['summary', 'series']);

// T-26
it('answers an unauthorized actor with a refusal, not a not-found, even for a deleted customer', function (string $action) {
    Log::spy();
    $customer = Customer::factory()->create();
    $customer->delete();
    Report::manager(['customers.view']);

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
        && $context['target_id'] === $customer->id)->once();
})->with(['summary', 'series']);

// T-19
it('gives a soft-deleted customer no report, and reports again once it is restored', function (string $action) {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '10.00');
    Report::manager();

    $customer->delete();

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(ModelNotFoundException::class);

    $customer->restore();

    expect(Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toBeArray();
})->with(['summary', 'series']);

it('re-reads the customer, so a stale loaded model deleted afterwards still gets a not-found', function (string $action) {
    $customer = Customer::factory()->create();
    Report::manager();
    $stale = Customer::query()->findOrFail($customer->id);

    Customer::query()->whereKey($customer->id)->firstOrFail()->delete();

    expect($stale->trashed())->toBeFalse()
        ->and(fn () => Report::run($action, $stale, '2026-05-01', '2026-05-31'))->toThrow(ModelNotFoundException::class);
})->with(['summary', 'series']);

// T-30
it('gives a hard-deleted or unknown customer a ModelNotFoundException', function (string $action, string $kind) {
    $customer = Customer::factory()->create();
    Report::manager();

    if ($kind === 'hard-deleted') {
        $customer->forceDelete();
    } else {
        $customer = Customer::factory()->make();
        $customer->forceFill(['id' => (string) Str::uuid7()]);
    }

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(ModelNotFoundException::class);
})->with(function () {
    foreach (['summary', 'series'] as $action) {
        foreach (['hard-deleted', 'unknown'] as $kind) {
            yield "{$kind}, {$action}" => [$action, $kind];
        }
    }
});

it('still refuses first when the customer no longer exists at all', function (string $action) {
    Log::spy();
    $customer = Customer::factory()->create();
    $customer->forceDelete();
    Report::manager(['orders.view']);

    expect(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
        && $context['ability'] === 'viewReport')->once();
})->with(['summary', 'series']);
