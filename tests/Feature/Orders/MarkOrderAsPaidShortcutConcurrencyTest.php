<?php

// Story 0106a (T-11, T-11a, T-12) -- lock behaviour of the shortcut.
//
// T-11 needs a second session that really holds the `orders` row, so its fixture graph (customer, payment method, order)
// is committed on the probe connection and removed in `finally` BEFORE the test session reads anything, exactly as
// CollectInvoiceConcurrencyTest does; this file therefore seeds inside the test, never in beforeEach. No sleeps: a short
// innodb_lock_wait_timeout makes a blocked statement fail deterministically with 1205.
//
// T-11a pins the lock ORDER of the shortcut by its statement log (orders FOR UPDATE, then settings FOR SHARE + sequence
// FOR UPDATE, then the first locking read of invoices). A true two-session deadlock interleaving (both sessions holding
// their order lock before either takes the sequence lock) cannot be reproduced from one PHP process, so the statement
// order is the pin and consecutive numbering across two different orders is asserted sequentially.
//
// T-12 plays "the other writer" deterministically with a one-shot Gate::after hook: the caller's instance is stale, so
// only the guards on the locked row can notice.

use App\Actions\Invoices\IssueInvoiceForOrder;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Orders\Shortcut;

// T-11
test('two clicks: the second waits on the orders row lock (1205), then is refused as already paid; the loser writes no invoice and consumes no number (T-11)', function () {
    $probe = Numbering::probe();
    $now = now()->format('Y-m-d H:i:s');
    $customerId = (string) Str::uuid7();
    $orderId = (string) Str::uuid7();
    $methodId = $probe->table('payment_methods')->value('id');
    $createdMethod = $methodId === null;
    $methodId ??= (string) Str::uuid7();
    $result = [];

    try {
        if ($createdMethod) {
            $probe->table('payment_methods')->insert(['id' => $methodId, 'code' => 'bank_transfer', 'created_at' => $now, 'updated_at' => $now]);
        }

        $probe->table('customers')->insert(['id' => $customerId, 'name' => 'Probe Customer', 'email' => "probe-{$customerId}@example.test", 'created_at' => $now, 'updated_at' => $now]);
        $probe->table('orders')->insert([
            'id' => $orderId, 'order_number' => 'ORD-'.substr($orderId, 0, 8), 'customer_id' => $customerId, 'payment_method_id' => $methodId,
            'tax_rate' => '21.000', 'subtotal' => '800.00', 'tax_amount' => '168.00', 'shipping_amount' => '32.00', 'total' => '1000.00',
            'billing_country' => 'ES', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Only now does the test session read anything.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        Numbering::actingWith('orders.edit', 'invoices.collect', 'invoices.create');
        $order = Order::query()->findOrFail($orderId);
        $method = PaymentMethod::query()->findOrFail($methodId);
        $countersBefore = Numbering::snapshot();

        // The first click holds the order row.
        $probe->beginTransaction();
        $probe->table('orders')->where('id', $orderId)->lockForUpdate()->first();
        Numbering::shortLockWait();

        $waiter = null;

        try {
            Shortcut::run($order, $method);
        } catch (QueryException|DeadlockException $exception) {
            $waiter = $exception instanceof DeadlockException ? $exception->getPrevious() : $exception;
        }

        $result['waiterCode'] = $waiter instanceof QueryException ? (string) $waiter->errorInfo[1] : null;

        // The first click finishes: its settlement becomes visible on commit.
        $probe->table('orders')->where('id', $orderId)->update(['payment_status' => 'paid', 'collected_amount' => '1000.00']);
        $probe->commit();

        $result['secondErrors'] = Collecting::errors(fn () => Shortcut::run($order, $method));
        $result['invoices'] = $probe->table('invoices')->where('order_id', $orderId)->count();
        $result['countersUnchanged'] = Numbering::snapshot() === $countersBefore;
    } finally {
        Numbering::restoreLockWait();

        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        if ($probe->transactionLevel() > 0) {
            $probe->rollBack();
        }

        $probe->table('invoices')->where('order_id', $orderId)->delete();
        $probe->table('orders')->where('id', $orderId)->delete();
        $probe->table('customers')->where('id', $customerId)->delete();

        if ($createdMethod) {
            $probe->table('payment_methods')->where('id', $methodId)->delete();
        }
    }

    expect($result['waiterCode'])->toBe('1205')
        ->and($result['secondErrors'])->toBe(['payment_status' => [__('orders.payment.already_paid')]])
        ->and($result['invoices'])->toBe(0)
        ->and($result['countersUnchanged'])->toBeTrue();
});

// T-11a
describe('lock order', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        Shortcut::prepare();
        Shortcut::actor();
    });

    test('situation 1 locks orders FOR UPDATE first, then settings FOR SHARE and the sequence FOR UPDATE, and only then takes its first locking read of invoices (T-11a, B-1)', function () {
        $order = Shortcut::situation(1);

        $statements = Shortcut::statements(fn () => Shortcut::run($order));

        $firstIndex = fn (callable $matches): int|false|null => array_key_first(array_filter($statements, $matches));
        $orderLock = $firstIndex(fn (string $sql): bool => str_contains($sql, 'from `orders`') && str_contains($sql, 'for update'));
        $settings = $firstIndex(fn (string $sql): bool => str_contains($sql, 'invoice_settings') && (str_contains($sql, 'for share') || str_contains($sql, 'in share mode')));
        $sequence = $firstIndex(fn (string $sql): bool => str_contains($sql, 'invoice_sequences') && str_contains($sql, 'for update'));
        $invoiceLock = $firstIndex(fn (string $sql): bool => str_contains($sql, 'from `invoices`') && str_contains($sql, 'for update'));

        expect($orderLock)->not->toBeNull()
            ->and($settings)->not->toBeNull()
            ->and($sequence)->not->toBeNull()
            ->and($invoiceLock)->not->toBeNull()
            ->and($orderLock)->toBeLessThan($settings)
            ->and($settings)->toBeLessThanOrEqual($sequence)
            ->and($sequence)->toBeLessThan($invoiceLock);
    });

    test('situation 3, where nothing is issued, takes no settings or sequence lock at all (T-11a)', function () {
        $order = Shortcut::situation(3);

        $statements = Shortcut::statements(fn () => Shortcut::run($order));

        expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'invoice_settings') || str_contains($sql, 'invoice_sequences'))))->toBe([]);
    });

    test('the shortcut on one order and an issue on a different uninvoiced order get two consecutive numbers and each order its own invoice (T-11a)', function () {
        $first = Shortcut::situation(1);
        $second = Invoicing::thousandOrder();

        Shortcut::run($first);
        app(IssueInvoiceForOrder::class)($second, null, auth()->user());

        $numbers = [
            Invoice::query()->where('order_id', $first->id)->sole()->sequence_number,
            Invoice::query()->where('order_id', $second->id)->sole()->sequence_number,
        ];

        expect($numbers)->toBe([1, 2])
            ->and(Invoice::query()->where('order_id', $first->id)->whereNotNull('collected_at')->count())->toBe(1)
            ->and(Invoice::query()->where('order_id', $second->id)->whereNull('collected_at')->count())->toBe(1);
    });
});

// T-12
describe('racing writers', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        Shortcut::prepare();
        Shortcut::actor();
    });

    test('a line edit that lands first marks the order out of date: the shortcut refuses and writes nothing (T-12)', function () {
        $order = Shortcut::situation(3);
        $before = Collecting::snapshot($order);
        $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['invoice_out_of_date_at' => now()]));

        expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.out_of_date')]]);

        expect($hook['fired'])->toBe(1)
            ->and(Collecting::snapshot($order)['invoices'])->toBe($before['invoices']);
    });

    test('a collection that lands first leaves the shortcut refusing as already paid and its collector untouched (T-12)', function () {
        $order = Shortcut::situation(4);
        $open = Invoice::query()->where('order_id', $order->id)->whereNull('collected_at')->sole();
        $other = User::factory()->create();
        $hook = Shortcut::interleave(function () use ($open, $order, $other): void {
            DB::table('invoices')->where('id', $open->id)->update(['collected_at' => now(), 'collected_by' => $other->id, 'collection_payment_method_id' => Collecting::method()->id, 'collection_type' => 'card']);
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'paid', 'collected_amount' => '1000.00']);
        });

        expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.already_paid')]]);

        expect($hook['fired'])->toBe(1)
            ->and(Invoice::query()->findOrFail($open->id)->collected_by)->toBe($other->id)
            ->and(Invoice::query()->findOrFail($open->id)->collection_type)->toBe('card');
    });

    test('an undo that lands first: the shortcut collects every invoice and the collected amount equals what is collected afterwards (T-12)', function () {
        $order = Shortcut::situation(4);
        $collected = Invoice::query()->where('order_id', $order->id)->whereNotNull('collected_at')->sole();
        $hook = Shortcut::interleave(function () use ($collected, $order): void {
            DB::table('invoices')->where('id', $collected->id)->update(['collected_at' => null, 'collected_by' => null, 'collection_payment_method_id' => null, 'collection_type' => null]);
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'pending_payment', 'collected_amount' => '0.00']);
        });

        Shortcut::run($order);

        $fresh = $order->fresh();
        $collectedTotal = Invoice::query()->where('order_id', $order->id)->whereNotNull('collected_at')->sum('total');

        expect($hook['fired'])->toBe(1)
            ->and($fresh->payment_status->value)->toBe('paid')
            ->and($fresh->collected_amount)->toBe('1000.00')
            ->and((string) $collectedTotal)->toBe('1000.00');
    });

    test('a refund that lands first leaves a stored refund state and the shortcut refuses as refunded-blocked (T-12)', function () {
        $order = Shortcut::situation(4);
        $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'partially_refunded', 'refunded_amount' => '100.00']));

        expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.refunded_blocked')]]);

        expect($hook['fired'])->toBe(1)
            ->and(Invoice::query()->where('order_id', $order->id)->whereNull('collected_at')->count())->toBe(1);
    });
});
