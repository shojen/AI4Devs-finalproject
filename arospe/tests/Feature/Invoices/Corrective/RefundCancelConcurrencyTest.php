<?php

// Story 0107 (T-22) -- a refund or a cancellation racing another writer of the same order, on a real second connection.
//
// Every test commits its fixture graph (customer, payment method, order, one line of 10 x 100.00, its invoices) on the probe
// connection BEFORE the test session reads anything, exactly as MarkOrderAsPaidShortcutConcurrencyTest does, so this file
// seeds inside the test and never in beforeEach. The probe then plays "the other writer": it holds the `orders` row, the
// test session's call must wait on it and fail with 1205 (a short innodb_lock_wait_timeout keeps it deterministic, no
// sleeps), and the other writer's committed effects land when the probe commits. The test session was started before that
// commit, so under REPEATABLE READ its plain reads would still see the old rows; production opens its transaction after the
// order lock, so the harness rolls the stale session transaction back, opens a fresh one and re-arranges its prerequisites
// before the second attempt, and the call then decides on exactly the rows the winner left behind.
//
// There is no regeneration action yet (story 0108), so a refund racing a regeneration cannot be written; the line edit of
// that story is represented by its committed effect (the out-of-date mark and the lowered line).

use App\Enums\OrderStatus;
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

/**
 * Commit the fixture on the probe connection: an order of 1000.00 (one line, 10 x 100.00, no tax, no shipping) and its
 * standard invoices, issued one day apart so the newest is unambiguous.
 *
 * @param  array<string, mixed>  $orderState  Columns of the order row that differ from a paid, fully collected order.
 * @param  list<array{amount: string, collected: bool}>  $invoices
 * @return array{order: string, customer: string, method: string, item: string, createdMethod: bool, invoices: list<string>}
 */
function raceFixture(Connection $probe, array $orderState, array $invoices): array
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
    $probe->table('orders')->insert(array_replace([
        'id' => $ids['order'], 'order_number' => 'ORD-'.substr($ids['order'], -8), 'customer_id' => $ids['customer'], 'payment_method_id' => $ids['method'],
        'status' => 'pending', 'payment_status' => 'paid', 'collected_amount' => '1000.00', 'refunded_amount' => '0.00',
        'tax_rate' => null, 'subtotal' => '1000.00', 'tax_amount' => '0.00', 'shipping_amount' => '0.00', 'total' => '1000.00',
        'billing_country' => 'ES', 'created_at' => $now, 'updated_at' => $now,
    ], $orderState));
    $probe->table('order_items')->insert([
        'id' => $ids['item'], 'order_id' => $ids['order'], 'product_name' => 'Probe pin', 'product_sku' => 'PIN-1', 'quantity' => 10,
        'unit_price' => '100.00', 'line_total' => '1000.00', 'refunded_quantity' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach ($invoices as $index => $invoice) {
        $ids['invoices'][] = raceInsertInvoice($probe, $ids, [
            'sequence_number' => 4_000_001 + $index,
            'issued_at' => '2026-06-0'.($index + 1).' 10:00:00',
            'subtotal' => $invoice['amount'], 'total' => $invoice['amount'],
        ] + ($invoice['collected'] ? raceCollection($ids['method'], $now) : []));
    }

    return $ids;
}

/**
 * @param  array<string, mixed>  $ids
 * @param  array<string, mixed>  $columns
 */
function raceInsertInvoice(Connection $probe, array $ids, array $columns): string
{
    $id = (string) Str::uuid7();
    $now = '2026-06-01 09:00:00';

    $probe->table('invoices')->insert(array_replace([
        'id' => $id, 'order_id' => $ids['order'], 'order_number' => 'ORD-'.substr($ids['order'], -8), 'type' => 'standard',
        'series' => 'standard', 'sequence_year' => 2026, 'sequence_number' => 4_000_001, 'number' => 'PROBE-'.substr($id, -8),
        'issued_at' => $now, 'template' => 'classic', 'issuer_legal_name' => 'Arospe Handmade Sociedad Limitada', 'issuer_tax_id' => 'ESB12345678',
        'recipient_name' => 'Probe Customer', 'tax_rate' => null, 'subtotal' => '1000.00', 'tax_amount' => '0.00', 'shipping_amount' => '0.00',
        'total' => '1000.00', 'created_at' => $now, 'updated_at' => $now,
    ], $columns));

    return $id;
}

/**
 * @return array<string, mixed>
 */
function raceCollection(string $methodId, string $at): array
{
    return ['collected_at' => $at, 'collection_payment_method_id' => $methodId, 'collection_type' => 'card', 'collection_carried_over' => 0];
}

/**
 * Remove everything the fixture committed; the test session's own rows are rolled back first.
 *
 * @param  array<string, mixed>  $ids
 */
function raceCleanup(Connection $probe, array $ids): void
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

/**
 * Arrange the test session: seeded permissions, languages and issuer settings, and a signed-in actor.
 */
function raceSession(bool $canceller): void
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    $canceller ? Correcting::canceller() : Correcting::refunder();
}

/**
 * Run one race: the probe holds the order row, the call waits and fails with 1205, the other writer's effects commit, and
 * the call is made again on a fresh session transaction.
 *
 * @param  array<string, mixed>  $orderState
 * @param  list<array{amount: string, collected: bool}>  $invoices
 * @param  Closure(Connection, array<string, mixed>): void  $otherWriter  Applies the winner's committed effects.
 * @param  Closure(Order, array<string, mixed>): array<string, mixed>  $call  The refund or cancellation under test; its return value is reported.
 * @return array{waiterCode: string|null, result: array<string, mixed>, order: array<string, mixed>, invoices: list<array<string, mixed>>, refunds: int}
 */
function raceRun(array $orderState, array $invoices, Closure $otherWriter, Closure $call, bool $canceller = false): array
{
    $probe = Numbering::probe();
    $ids = null;

    try {
        $ids = raceFixture($probe, $orderState, $invoices);
        raceSession($canceller);

        $probe->beginTransaction();
        $probe->table('orders')->where('id', $ids['order'])->lockForUpdate()->first();
        Numbering::shortLockWait();

        $waiter = null;

        try {
            $call(Order::query()->findOrFail($ids['order']), $ids);
        } catch (QueryException|DeadlockException $exception) {
            $waiter = $exception instanceof DeadlockException ? $exception->getPrevious() : $exception;
        }

        $otherWriter($probe, $ids);
        $probe->commit();

        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        DB::connection()->beginTransaction();
        raceSession($canceller);

        $result = $call(Order::query()->findOrFail($ids['order']), $ids);

        return [
            'waiterCode' => $waiter instanceof QueryException ? (string) $waiter->errorInfo[1] : null,
            'result' => $result,
            'order' => (array) DB::table('orders')->where('id', $ids['order'])->first(),
            'invoices' => DB::table('invoices')->where('order_id', $ids['order'])->orderBy('issued_at')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'refunds' => DB::table('refunds')->where('order_item_id', $ids['item'])->count(),
        ];
    } finally {
        if ($ids !== null) {
            raceCleanup($probe, $ids);
        }
    }
}

/**
 * The corrective rows of a race, as signed totals.
 *
 * @param  list<array<string, mixed>>  $invoices
 * @return list<string>
 */
function raceCorrectiveTotals(array $invoices): array
{
    return array_values(array_map(fn (array $row): string => (string) $row['total'], array_filter($invoices, fn (array $row): bool => $row['type'] === 'corrective')));
}

test('a refund racing the undo of a collection waits on the order lock, then sees the order uncollected and is refused: nothing is refunded, no corrective is issued (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'paid', 'collected_amount' => '1000.00'],
        [['amount' => '1000.00', 'collected' => true]],
        function (Connection $probe, array $ids): void {
            $probe->table('invoices')->where('id', $ids['invoices'][0])->update(['collected_at' => null, 'collection_payment_method_id' => null, 'collection_type' => null]);
            $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'pending_payment', 'collected_amount' => '0.00']);
        },
        fn (Order $order, array $ids): array => Collecting::errors(fn () => Correcting::refund($order, 5)),
    );

    expect($race['waiterCode'])->toBe('1205')
        ->and(array_keys($race['result']))->toBe(['items'])
        ->and($race['order']['refunded_amount'])->toBe('0.00')
        ->and($race['order']['collected_amount'])->toBe('0.00')
        ->and($race['refunds'])->toBe(0)
        ->and(raceCorrectiveTotals($race['invoices']))->toBe([])
        ->and($race['invoices'][0]['voided_at'])->toBeNull();
});

test('a refund racing the collection of the remaining invoice waits, then refunds the whole order against both collected invoices: one corrective per invoice, newest first, none over-refunded (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'partially_paid', 'collected_amount' => '600.00'],
        [['amount' => '600.00', 'collected' => true], ['amount' => '400.00', 'collected' => false]],
        function (Connection $probe, array $ids): void {
            $probe->table('invoices')->where('id', $ids['invoices'][1])->update(raceCollection($ids['method'], '2026-06-02 11:00:00'));
            $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'paid', 'collected_amount' => '1000.00']);
        },
        function (Order $order, array $ids): array {
            Correcting::refund($order, 10);

            return [];
        },
    );

    $correctives = array_values(array_filter($race['invoices'], fn (array $row): bool => $row['type'] === 'corrective'));

    expect($race['waiterCode'])->toBe('1205')
        ->and(raceCorrectiveTotals($race['invoices']))->toBe(['-400.00', '-600.00'])
        ->and(array_column($correctives, 'corrects_invoice_id'))->toHaveCount(2)
        ->and(array_unique(array_column($correctives, 'corrects_invoice_id')))->toHaveCount(2)
        ->and($race['order']['refunded_amount'])->toBe('1000.00')
        ->and($race['order']['collected_amount'])->toBe('0.00')
        ->and($race['order']['payment_status'])->toBe('refunded')
        ->and($race['refunds'])->toBe(1);
});

test('a second refund racing a partial refund waits, then cannot take more units than are left, and the units that are left settle one corrective that voids the invoice (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'paid', 'collected_amount' => '1000.00'],
        [['amount' => '1000.00', 'collected' => true]],
        function (Connection $probe, array $ids): void {
            $probe->table('order_items')->where('id', $ids['item'])->update(['refunded_quantity' => 7]);
            $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'partially_refunded', 'refunded_amount' => '700.00', 'collected_amount' => '300.00']);
            raceInsertInvoice($probe, $ids, [
                'type' => 'corrective', 'reason' => 'refund', 'series' => 'corrective', 'sequence_number' => 4_000_900, 'corrects_invoice_id' => $ids['invoices'][0],
                'issued_at' => '2026-06-01 12:00:00', 'subtotal' => '-700.00', 'total' => '-700.00',
            ]);
        },
        function (Order $order, array $ids): array {
            $over = Collecting::errors(fn () => Correcting::refund($order, 5));
            $before = DB::table('invoices')->where('order_id', $order->id)->where('type', 'corrective')->count();
            Correcting::refund($order, 3);

            return ['over' => $over, 'correctivesBeforeTheRest' => $before];
        },
    );

    expect($race['waiterCode'])->toBe('1205')
        ->and(array_keys($race['result']['over']))->toBe(['items'])
        ->and($race['result']['correctivesBeforeTheRest'])->toBe(1)
        ->and(raceCorrectiveTotals($race['invoices']))->toBe(['-700.00', '-300.00'])
        ->and($race['invoices'][0]['voided_at'])->not->toBeNull()
        ->and($race['order']['refunded_amount'])->toBe('1000.00')
        ->and($race['order']['collected_amount'])->toBe('0.00')
        ->and($race['refunds'])->toBe(1);
});

test('a refund racing a full refund waits, then is refused as the order is already refunded: no second corrective, nothing written (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'paid', 'collected_amount' => '1000.00'],
        [['amount' => '1000.00', 'collected' => true]],
        function (Connection $probe, array $ids): void {
            $probe->table('order_items')->where('id', $ids['item'])->update(['refunded_quantity' => 10]);
            $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'refunded', 'status' => 'cancelled', 'refunded_amount' => '1000.00', 'collected_amount' => '0.00']);
            $probe->table('invoices')->where('id', $ids['invoices'][0])->update(['voided_at' => '2026-06-01 12:00:00']);
            raceInsertInvoice($probe, $ids, [
                'type' => 'corrective', 'reason' => 'refund', 'series' => 'corrective', 'sequence_number' => 4_000_900, 'corrects_invoice_id' => $ids['invoices'][0],
                'issued_at' => '2026-06-01 12:00:00', 'subtotal' => '-1000.00', 'total' => '-1000.00',
            ]);
        },
        fn (Order $order, array $ids): array => Collecting::errors(fn () => Correcting::refund($order, 1)),
    );

    expect($race['waiterCode'])->toBe('1205')
        ->and(array_keys($race['result']))->toBe(['items'])
        ->and(raceCorrectiveTotals($race['invoices']))->toBe(['-1000.00'])
        ->and($race['order']['refunded_amount'])->toBe('1000.00')
        ->and($race['refunds'])->toBe(0);
});

test('a refund racing a line edit waits, then is refused because the invoices are out of date: nothing is refunded and no corrective is issued (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'paid', 'collected_amount' => '1000.00'],
        [['amount' => '1000.00', 'collected' => true]],
        function (Connection $probe, array $ids): void {
            $probe->table('order_items')->where('id', $ids['item'])->update(['quantity' => 8, 'line_total' => '800.00']);
            $probe->table('orders')->where('id', $ids['order'])->update(['subtotal' => '800.00', 'total' => '800.00', 'invoice_out_of_date_at' => '2026-06-01 12:00:00']);
        },
        fn (Order $order, array $ids): array => Collecting::errors(fn () => Correcting::refund($order, 5)),
    );

    expect($race['waiterCode'])->toBe('1205')
        ->and($race['result'])->toBe(['items' => [__('invoices.errors.out_of_date')]])
        ->and($race['order']['refunded_amount'])->toBe('0.00')
        ->and($race['refunds'])->toBe(0)
        ->and(raceCorrectiveTotals($race['invoices']))->toBe([]);
});

test('a cancellation racing the collection of the invoice waits, then is refused because a live invoice is collected: the order stays open and no corrective is issued (T-22)', function () {
    $race = raceRun(
        ['payment_status' => 'pending_payment', 'collected_amount' => '0.00'],
        [['amount' => '1000.00', 'collected' => false]],
        function (Connection $probe, array $ids): void {
            $probe->table('invoices')->where('id', $ids['invoices'][0])->update(raceCollection($ids['method'], '2026-06-01 11:00:00'));
            $probe->table('orders')->where('id', $ids['order'])->update(['payment_status' => 'paid', 'collected_amount' => '1000.00']);
        },
        fn (Order $order, array $ids): array => Collecting::errors(fn () => Correcting::cancel($order)),
        canceller: true,
    );

    expect($race['waiterCode'])->toBe('1205')
        ->and($race['result'])->toBe(['status' => [__('orders.cancellation.collected_invoices')]])
        ->and($race['order']['status'])->toBe(OrderStatus::Pending->value)
        ->and(raceCorrectiveTotals($race['invoices']))->toBe([])
        ->and($race['invoices'][0]['voided_at'])->toBeNull();
});
