<?php

// Story 0108 (T-9, T-25, T-25b; FD-6, Q-0108-4) -- regeneration needs invoices.create, and also invoices.collect when something is
// collected (the carried-over invoice is a collection recorded under the regenerator's name). Refusals happen before any state is
// read and are logged once with target type `order` and the order id.

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
});

function uncollectedOutOfDateOrder()
{
    $order = Correcting::order();
    Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');

    return Regenerating::edit($order, '800.00');
}

test('invoices.create alone regenerates an order with nothing collected (T-9)', function () {
    $order = uncollectedOutOfDateOrder();
    Regenerating::regenerator('invoices.create');

    Regenerating::run($order);

    expect($order->fresh()->invoice_out_of_date_at)->toBeNull()
        ->and(Correcting::correctives($order))->toHaveCount(2);
});

test('a Super Admin regenerates (T-9)', function () {
    [$order] = Regenerating::workedExample();
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $this->actingAs($admin);

    Regenerating::run($order);

    expect($order->fresh()->invoice_out_of_date_at)->toBeNull();
});

test('a caller without invoices.create is refused before any state is read, whatever the order state, and nothing is written (T-9, T-25)', function (array $permissions) {
    [$order] = Regenerating::workedExample();
    $actor = User::factory()->create();

    if ($permissions !== []) {
        $actor->givePermissionTo($permissions);
    }

    $this->actingAs($actor);
    $before = Collecting::snapshot($order);
    $counters = Numbering::snapshot();
    $stale = $order->fresh();
    $touched = [];

    DB::listen(function ($query) use (&$touched): void {
        if (preg_match('/\b(invoices|orders|order_items|invoice_sequences|invoice_settings)\b/i', $query->sql) === 1) {
            $touched[] = $query->sql;
        }
    });

    expect(fn () => app(RegenerateOrderInvoices::class)($stale))->toThrow(AuthorizationException::class)
        ->and($touched)->toBe([])
        ->and(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters);
})->with([
    'no permission' => [[]],
    'invoices.view' => [['invoices.view']],
    'invoices.send' => [['invoices.send']],
    'invoices.collect' => [['invoices.collect']],
    'orders.edit' => [['orders.edit']],
]);

test('a refusal writes exactly one warning with target type order and the order id, and no amounts (T-25)', function () {
    [$order] = Regenerating::workedExample();
    $actor = User::factory()->create();
    $actor->givePermissionTo('invoices.view');
    $this->actingAs($actor);
    Log::spy();

    expect(fn () => app(RegenerateOrderInvoices::class)($order->fresh()))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['target_type'] ?? null) === 'order'
            && ($context['target_id'] ?? null) === $order->id
            && ! str_contains((string) json_encode($context), '800.00'))
        ->once();
});

test('an unauthenticated caller is refused and logged without an actor id (T-25)', function () {
    [$order] = Regenerating::workedExample();
    auth()->logout();
    Log::spy();

    expect(fn () => app(RegenerateOrderInvoices::class)($order->fresh()))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === null
            && ($context['target_type'] ?? null) === 'order'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
});

test('a permitted call logs no refusal (T-25)', function () {
    [$order] = Regenerating::workedExample();
    Regenerating::regenerator();
    Log::spy();

    Regenerating::run($order);

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'Privileged action refused');
});

test('invoices.create without invoices.collect is refused before the transaction when something is collected, and allowed when nothing is (T-25b)', function () {
    [$order] = Regenerating::workedExample();
    Regenerating::regenerator('invoices.create');
    $before = Collecting::snapshot($order);
    $counters = Numbering::snapshot();
    $fresh = $order->fresh();
    Log::spy();

    $statements = Correcting::statements(function () use ($fresh): void {
        expect(fn () => app(RegenerateOrderInvoices::class)($fresh))->toThrow(AuthorizationException::class);
    });

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(Correcting::firstIndex($statements, fn (string $sql): bool => Correcting::locks($sql, 'orders')))->toBeNull();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['target_type'] ?? null) === 'order'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
});

test('a race that makes the collected amount positive after the pre-read is refused inside the transaction and rolls back (T-25b)', function () {
    $order = uncollectedOutOfDateOrder();
    Regenerating::regenerator('invoices.create');
    $counters = Numbering::snapshot();
    $collected = false;
    expect(class_exists(RegenerateOrderInvoices::class))->toBeTrue();

    // The first locking read of the order is the transaction's own: collect an invoice just before it, as a concurrent writer would have.
    DB::listen(function ($query) use ($order, &$collected): void {
        $sql = strtolower($query->sql);

        if (! $collected && str_contains($sql, 'from `orders`') && str_contains($sql, 'for update')) {
            $collected = true;
            DB::table('orders')->where('id', $order->id)->update(['collected_amount' => '100.00']);
            DB::table('invoices')->where('order_id', $order->id)->where('type', 'standard')->orderBy('sequence_number')->limit(1)->update([
                'collected_at' => now(), 'collection_payment_method_id' => Collecting::method()->id, 'collection_type' => 'transfer', 'collection_carried_over' => 0,
            ]);
        }
    });

    expect(fn () => Regenerating::run($order))->toThrow(AuthorizationException::class)
        ->and(Correcting::correctives($order))->toHaveCount(0)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
});
