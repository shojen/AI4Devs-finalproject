<?php

// Story 0108 (T-18, T-19; FD-7) -- regeneration racing another writer of the same order, on a real second connection.
//
// Every test commits its fixture graph on the probe connection BEFORE the test session reads anything, exactly as
// RefundCancelConcurrencyTest does (so this file seeds inside the test and never in beforeEach). The probe plays "the other writer":
// it holds the `orders` row, the test session's call waits on it and fails with 1205 (a short innodb_lock_wait_timeout keeps it
// deterministic, no sleeps), and the other writer's committed effects land when the probe commits. The harness then rolls the stale
// session transaction back, opens a fresh one and calls again, which now decides on the rows the winner left behind.

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Actions\Orders\UpdateOrderItemQuantity;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

/**
 * Commit an out-of-date order of 800.00 (one line) with two uncollected invoices of 600.00 and 400.00 on the probe connection.
 *
 * @return array{order: string, customer: string, method: string, item: string, createdMethod: bool, invoices: list<string>}
 */
function regenFixture(Connection $probe): array
{
    $now = '2026-06-01 09:00:00';
    $ids = [
        'order' => (string) Str::uuid7(),
        'customer' => (string) Str::uuid7(),
        'item' => (string) Str::uuid7(),
        'method' => $probe->table('payment_methods')->value('id'),
        'invoices' => [],
    ];
    $ids['createdMethod'] = $ids['method'] === null;
    $ids['method'] ??= (string) Str::uuid7();

    if ($ids['createdMethod']) {
        $probe->table('payment_methods')->insert(['id' => $ids['method'], 'code' => 'bank_transfer', 'created_at' => $now, 'updated_at' => $now]);
    }

    $probe->table('customers')->insert(['id' => $ids['customer'], 'name' => 'Probe Customer', 'email' => "probe-{$ids['customer']}@example.test", 'created_at' => $now, 'updated_at' => $now]);
    $probe->table('orders')->insert([
        'id' => $ids['order'], 'order_number' => 'ORD-'.substr($ids['order'], -8), 'customer_id' => $ids['customer'], 'payment_method_id' => $ids['method'],
        'status' => 'pending', 'payment_status' => 'pending_payment', 'collected_amount' => '0.00', 'refunded_amount' => '0.00',
        'tax_rate' => null, 'subtotal' => '800.00', 'tax_amount' => '0.00', 'shipping_amount' => '0.00', 'total' => '800.00',
        'invoice_out_of_date_at' => $now, 'billing_country' => 'ES', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $probe->table('order_items')->insert([
        'id' => $ids['item'], 'order_id' => $ids['order'], 'product_name' => 'Probe pin', 'product_sku' => 'PIN-1', 'quantity' => 8,
        'unit_price' => '100.00', 'line_total' => '800.00', 'refunded_quantity' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach (['600.00', '400.00'] as $index => $amount) {
        $id = (string) Str::uuid7();
        $probe->table('invoices')->insert([
            'id' => $id, 'order_id' => $ids['order'], 'order_number' => 'ORD-'.substr($ids['order'], -8), 'type' => 'standard',
            'series' => 'standard', 'sequence_year' => 2026, 'sequence_number' => 4_000_001 + $index, 'number' => 'PROBE-'.substr($id, -8),
            'issued_at' => '2026-06-0'.($index + 1).' 10:00:00', 'template' => 'classic', 'issuer_legal_name' => 'Arospe Handmade Sociedad Limitada',
            'issuer_tax_id' => 'ESB12345678', 'recipient_name' => 'Probe Customer', 'tax_rate' => null, 'subtotal' => $amount, 'tax_amount' => '0.00',
            'shipping_amount' => '0.00', 'total' => $amount, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $ids['invoices'][] = $id;
    }

    return $ids;
}

/**
 * @param  array<string, mixed>  $ids
 */
function regenCleanup(Connection $probe, array $ids): void
{
    Numbering::restoreLockWait();

    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }

    if ($probe->transactionLevel() > 0) {
        $probe->rollBack();
    }

    $probe->table('invoices')->where('order_id', $ids['order'])->where('type', 'corrective')->delete();
    $probe->table('invoices')->where('order_id', $ids['order'])->delete();
    $probe->table('orders')->where('id', $ids['order'])->delete();
    $probe->table('customers')->where('id', $ids['customer'])->delete();

    if ($ids['createdMethod']) {
        $probe->table('payment_methods')->where('id', $ids['method'])->delete();
    }
}

function regenSession(): void
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    Regenerating::regenerator();
}

/**
 * Run one race: the probe holds the order row, the call waits and fails with 1205, the other writer's effects commit, and the call is
 * made again on a fresh session transaction.
 *
 * @param  Closure(Connection, array<string, mixed>): void  $otherWriter
 * @return array{waiterCode: string|null, errors: array<string, list<string>>, order: array<string, mixed>, invoices: list<array<string, mixed>>, counters: array<string, mixed>, before: array<string, mixed>}
 */
function regenRace(Closure $otherWriter): array
{
    $probe = Numbering::probe();
    $ids = null;

    try {
        $ids = regenFixture($probe);
        regenSession();

        $probe->beginTransaction();
        $probe->table('orders')->where('id', $ids['order'])->lockForUpdate()->first();
        Numbering::shortLockWait();

        $waiter = null;

        try {
            app(RegenerateOrderInvoices::class)(Order::query()->findOrFail($ids['order']));
        } catch (QueryException|DeadlockException $exception) {
            $waiter = $exception instanceof DeadlockException ? $exception->getPrevious() : $exception;
        }

        $otherWriter($probe, $ids);
        $probe->commit();

        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        DB::connection()->beginTransaction();
        regenSession();
        $counters = Numbering::snapshot();
        $before = (array) DB::table('orders')->where('id', $ids['order'])->first();

        $errors = Collecting::errors(fn () => app(RegenerateOrderInvoices::class)(Order::query()->findOrFail($ids['order'])));

        return [
            'waiterCode' => $waiter instanceof QueryException ? (string) $waiter->errorInfo[1] : null,
            'errors' => $errors,
            'order' => (array) DB::table('orders')->where('id', $ids['order'])->first(),
            'invoices' => DB::table('invoices')->where('order_id', $ids['order'])->orderBy('sequence_number')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'counters' => Numbering::snapshot(),
            'before' => ['counters' => $counters, 'order' => $before],
        ];
    } finally {
        if ($ids !== null) {
            regenCleanup($probe, $ids);
        }
    }
}

test('a double click waits on the order lock with 1205, then is refused as not out of date and consumes nothing (T-18)', function () {
    $race = regenRace(function (Connection $probe, array $ids): void {
        // The first click's committed effect: the invoices are voided and the mark cleared.
        $probe->table('invoices')->where('order_id', $ids['order'])->update(['voided_at' => '2026-06-01 12:00:00']);
        $probe->table('orders')->where('id', $ids['order'])->update(['invoice_out_of_date_at' => null]);
    });

    expect($race['waiterCode'])->toBe('1205')
        ->and($race['errors'])->not->toBe([])
        ->and(array_merge(...array_values($race['errors'])))->toContain(__('invoices.errors.not_out_of_date'))
        ->and($race['counters'])->toBe($race['before']['counters'])
        ->and(array_values(array_filter($race['invoices'], fn (array $row): bool => $row['type'] === 'corrective')))->toBe([]);
});

test('a collection racing the regeneration is read at the lock: the collected amount is never stale, it is carried over (T-19)', function () {
    $race = regenRace(function (Connection $probe, array $ids): void {
        $probe->table('invoices')->where('id', $ids['invoices'][0])->update([
            'collected_at' => '2026-06-01 11:00:00', 'collection_payment_method_id' => $ids['method'], 'collection_type' => 'card', 'collection_carried_over' => 0,
        ]);
        $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'partially_paid', 'collected_amount' => '600.00']);
    });

    $live = array_values(array_filter($race['invoices'], fn (array $row): bool => $row['type'] === 'standard' && $row['voided_at'] === null));

    expect($race['waiterCode'])->toBe('1205')
        ->and($race['errors'])->toBe([])
        ->and(array_column($live, 'total'))->toBe(['600.00', '200.00'])
        ->and($live[0]['collected_at'])->not->toBeNull()
        ->and($live[0]['collection_carried_over'])->toBe(1)
        ->and($live[1]['collected_at'])->toBeNull()
        ->and($race['order']['collected_amount'])->toBe('600.00')
        ->and($race['order']['invoice_out_of_date_at'])->toBeNull();
});

test('a cancellation racing the regeneration wins: the regeneration is then refused and issues nothing (T-19)', function () {
    $race = regenRace(function (Connection $probe, array $ids): void {
        $probe->table('invoices')->where('order_id', $ids['order'])->update(['voided_at' => '2026-06-01 12:00:00']);
        $probe->table('orders')->where('id', $ids['order'])->update(['status' => 'cancelled', 'invoice_out_of_date_at' => null]);
    });

    expect($race['waiterCode'])->toBe('1205')
        ->and(array_merge(...array_values($race['errors'])))->toContain(__('invoices.errors.not_out_of_date'))
        ->and($race['counters'])->toBe($race['before']['counters'])
        ->and($race['order']['status'])->toBe('cancelled');
});

test('an edit after a regeneration marks the order again, against the new invoices (T-19)', function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    Regenerating::regenerator('invoices.create', 'invoices.collect', 'orders.edit');
    [$order, $first, $second] = Regenerating::workedExample();

    Regenerating::run($order);

    expect($order->fresh()->invoice_out_of_date_at)->toBeNull();

    app(UpdateOrderItemQuantity::class)($order->fresh(), Correcting::line($order)->id, 9);

    $new = Regenerating::issued($order, [$first, $second]);

    expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull()
        ->and($new->every(fn ($invoice): bool => $invoice->voided_at === null))->toBeTrue()
        ->and(Regenerating::live($order)->pluck('id')->sort()->values()->all())->toBe($new->pluck('id')->sort()->values()->all());
});
