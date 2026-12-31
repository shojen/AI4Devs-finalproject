<?php

// Story 0107 (T-7, T-14, T-20, T-21, T-21b, T-23, T-24; FD-1, FD-9, FD-10, C-1, C-2, C-5, C-6) -- the highest-risk part: a
// refund or a cancellation is all-or-nothing (stock included), numbering refusals arrive on `items` / `status` with their
// original messages, the statements are issued in the documented lock order, the new invoice actions never open their own
// transaction, and the order figures keep their invariants over a seeded random walk.

use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Actions\Invoices\CreateCorrectiveInvoice;
use App\Actions\Invoices\IssueRefundCorrectives;
use App\Actions\Invoices\VoidLiveInvoices;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderFullyRefunded;
use App\Exceptions\OrderCancellationBlockedException;
use App\Models\Invoice;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    $this->actor = Correcting::canceller();
});

/**
 * Break the corrective numbering (or a later write) the way the case names; returns the message the caller must receive,
 * or null when the failure is a plain RuntimeException with the message "forced failure".
 */
function breakCorrectiveWrites(string $case): ?string
{
    switch ($case) {
        case 'number collision':
            Invoice::factory()->standard()->forOrder(Invoicing::order())->create(['number' => 'r2026-00001']);

            return __('invoices.errors.number_collision');
        case 'counter overflow':
            Numbering::arrange(InvoiceType::Corrective, 4294967295, 2026);

            return __('invoice-settings.numbering.overflow');
        case 'clock skew':
            Numbering::arrange(InvoiceType::Corrective, 5, 2026, Numbering::at('2026-12-31 00:00:00'));

            return __('invoice-settings.numbering.clock_skew');
        case 'failure after the first of two correctives':
            $inserts = 0;
            DB::listen(function ($query) use (&$inserts): void {
                if (str_starts_with(strtolower($query->sql), 'insert into `invoices`') && ++$inserts === 2) {
                    throw new RuntimeException('forced failure');
                }
            });

            return null;
        case 'failure while voiding':
            DB::listen(function ($query): void {
                if (str_starts_with(strtolower($query->sql), 'update `invoices` set `voided_at`')) {
                    throw new RuntimeException('forced failure');
                }
            });

            return null;
        case 'failure in the collection sync':
            DB::listen(function ($query): void {
                if (str_starts_with(strtolower($query->sql), 'update `orders`') && str_contains(strtolower($query->sql), '`collected_amount`')) {
                    throw new RuntimeException('forced failure');
                }
            });

            return null;
    }

    return null;
}

dataset('corrective_failures', [
    'number collision', 'counter overflow', 'clock skew', 'failure after the first of two correctives', 'failure in the collection sync',
]);

test('a refund that fails while issuing its correctives rolls everything back, stock included, dispatches nothing and re-keys numbering refusals on items with their original message (T-14, C-5)', function (string $case) {
    Event::fake([OrderFullyRefunded::class]);
    $order = Correcting::order();
    Correcting::invoice($order, '600.00', true);
    Correcting::invoice($order, '400.00', true);
    $line = Correcting::line($order);
    $expected = breakCorrectiveWrites($case);
    $world = Correcting::world();

    $call = fn () => Correcting::refund($order, 10, 0, [$line->id => 10]);

    if ($expected === null) {
        expect($call)->toThrow(RuntimeException::class, 'forced failure');
    } else {
        expect(Collecting::errors($call))->toBe(['items' => [$expected]]);
    }

    expect(Correcting::world())->toBe($world);
    Event::assertNotDispatched(OrderFullyRefunded::class);
})->with('corrective_failures');

test('a cancellation that fails while voiding rolls everything back, stock included, and re-keys numbering refusals on status with their original message (T-14, C-5)', function (string $case) {
    $order = Correcting::order();
    Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');

    if ($case === 'failure in the collection sync') {
        // Nothing is collected, so a sync over consistent rows writes nothing; a stale stored amount makes it really write.
        $order->forceFill(['collected_amount' => '10.00'])->save();
    }

    $expected = breakCorrectiveWrites($case);
    $world = Correcting::world();

    $call = fn () => Correcting::cancel($order, true);

    if ($expected === null) {
        expect($call)->toThrow(RuntimeException::class, 'forced failure');
    } else {
        expect(Collecting::errors($call))->toBe(['status' => [$expected]]);
    }

    expect(Correcting::world())->toBe($world)
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending);
})->with(['number collision', 'counter overflow', 'clock skew', 'failure after the first of two correctives', 'failure while voiding', 'failure in the collection sync']);

// --- Lock order (T-20, T-21) ------------------------------------------------------------------------------------

/**
 * The locking reads and invoice inserts of a callback, as ordered tags.
 *
 * @return array{tags: list<string>, statements: list<string>}
 */
function lockTrace(Closure $callback): array
{
    $statements = Correcting::statements($callback);
    $tags = [];

    foreach ($statements as $sql) {
        $tag = match (true) {
            Correcting::locks($sql, 'orders') => 'orders',
            Correcting::locks($sql, 'products') => 'products',
            Correcting::locks($sql, 'product_variants') => 'variants',
            Correcting::locks($sql, 'order_items') => 'order_items',
            Correcting::locks($sql, 'invoice_settings') => 'settings',
            Correcting::locks($sql, 'invoice_sequences') => 'sequences',
            Correcting::locks($sql, 'invoices') => 'invoices-lock',
            str_contains($sql, 'from `invoices`') => 'invoices-plain',
            str_starts_with($sql, 'insert into `invoices`') => 'invoices-insert',
            default => null,
        };

        if ($tag !== null) {
            $tags[] = $tag;
        }
    }

    return ['tags' => $tags, 'statements' => $statements];
}

/**
 * The invoice_sequences locking statements of a trace; each must lock both series in one ORDER BY series read.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function sequenceLocks(array $statements): array
{
    return array_values(array_filter($statements, fn (string $sql): bool => Correcting::locks($sql, 'invoice_sequences')));
}

/**
 * @param  list<string>  $tags
 * @param  list<string>  $expectedOrder  Tags that must appear in this order (first occurrence of each).
 */
function expectInOrder(array $tags, array $expectedOrder): void
{
    $previous = -1;

    foreach ($expectedOrder as $tag) {
        $position = array_search($tag, $tags, true);

        expect($position)->not->toBeFalse("tag {$tag} missing from ".implode(',', $tags))
            ->and($position)->toBeGreaterThan($previous, "tag {$tag} out of order in ".implode(',', $tags));
        $previous = $position;
    }
}

test('T-20: a cancellation with stock return locks orders, products, order_items, settings and the sequence, then the invoices, with no locking read of invoices before the sequence lock', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');

    $trace = lockTrace(fn () => Correcting::cancel($order, true));
    $tags = $trace['tags'];

    expectInOrder($tags, ['orders', 'invoices-plain', 'products', 'order_items', 'settings', 'sequences', 'invoices-lock', 'invoices-insert']);
    $sequenceLocks = sequenceLocks($trace['statements']);

    expect($sequenceLocks)->toHaveCount(1)
        ->and($sequenceLocks[0])->toContain('in (?, ?)')->toContain('order by `series`')
        ->and(array_search('invoices-lock', $tags, true))->toBeGreaterThan(array_search('sequences', $tags, true))
        ->and(array_search('invoices-plain', $tags, true))->toBeLessThan(array_search('products', $tags, true));
});

test('T-21: a refund, with and without a restock, locks orders, products (restock only), order_items, settings, the sequence and then invoices, and nothing else after the invoices read', function (bool $restock) {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    $line = Correcting::line($order);

    $trace = lockTrace(fn () => Correcting::refund($order, 2, 0, $restock ? [$line->id => 2] : []));
    $tags = $trace['tags'];

    expectInOrder($tags, array_merge(['orders', 'invoices-plain'], $restock ? ['products'] : [], ['order_items', 'settings', 'sequences', 'invoices-lock', 'invoices-insert']));

    $firstInvoiceLock = array_search('invoices-lock', $tags, true);
    $afterwards = array_slice($tags, $firstInvoiceLock);

    $sequenceLocks = sequenceLocks($trace['statements']);

    expect($sequenceLocks)->toHaveCount(1)
        ->and($sequenceLocks[0])->toContain('in (?, ?)')->toContain('order by `series`')
        ->and(in_array('products', $tags, true))->toBe($restock)
        ->and(array_search('sequences', $tags, true))->toBeLessThan($firstInvoiceLock)
        ->and(array_values(array_diff(array_unique($afterwards), ['invoices-lock', 'invoices-insert', 'invoices-plain'])))->toBe([]);
})->with([[false], [true]]);

test('T-7, T-21: a refund of a legacy order takes no numbering lock, issues nothing, and the sync is the only locking read of invoices, after the writes; the collected amount is re-synced (C-6)', function () {
    $order = Correcting::order(overrides: ['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);
    $counters = Numbering::snapshot();

    $trace = lockTrace(fn () => Correcting::refund($order, 2));
    $last = array_key_last($trace['statements']);
    $lastRefundInsert = collect($trace['statements'])->keys()->filter(fn (int $index): bool => str_starts_with($trace['statements'][$index], 'insert into `refunds`'))->last();
    $firstInvoiceLock = collect($trace['statements'])->keys()->first(fn (int $index): bool => Correcting::locks($trace['statements'][$index], 'invoices'));

    expect($trace['tags'])->not->toContain('settings')
        ->and($trace['tags'])->not->toContain('sequences')
        ->and($trace['tags'])->not->toContain('invoices-insert')
        ->and($firstInvoiceLock)->toBeGreaterThan($lastRefundInsert)
        ->and($last)->toBeGreaterThan($lastRefundInsert)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(Correcting::correctives($order))->toHaveCount(0)
        ->and((string) $order->fresh()->collected_amount)->toBe('800.00')
        ->and(DB::table('orders')->where('id', $order->id)->sum('collected_amount'))->toEqual(800);
});

// --- Transaction contract (T-21b) -----------------------------------------------------------------------------

test('T-21b: the invoice writers open no transaction of their own and refuse to run outside one', function () {
    foreach (['CreateCorrectiveInvoice', 'IssueRefundCorrectives', 'VoidLiveInvoices', 'AllocateRefundToInvoices'] as $class) {
        $path = app_path("Actions/Invoices/{$class}.php");

        expect(file_exists($path))->toBeTrue("{$class} does not exist")
            ->and(file_get_contents($path))->not->toContain('DB::transaction')
            ->and(file_get_contents($path))->not->toContain('->transaction(');
    }

    $order = Correcting::order();
    $invoice = Correcting::invoice($order, null, true);
    $locked = $order->fresh();

    Numbering::withoutTransaction(function () use ($locked, $invoice): void {
        expect(fn () => app(CreateCorrectiveInvoice::class)($invoice, '-1.00', InvoiceCorrectionReason::Refund, null))->toThrow(LogicException::class)
            ->and(fn () => app(IssueRefundCorrectives::class)($locked, [], null))->toThrow(LogicException::class)
            ->and(fn () => app(VoidLiveInvoices::class)($locked, InvoiceCorrectionReason::OrderCancelled, true, null))->toThrow(LogicException::class);
    });
});

// --- Auto-cancel and invariants (T-23, T-24) ---------------------------------------------------------------------

test('T-23: a fully refunded order whose collected invoice keeps its tax and shipping is auto-cancelled, not blocked by the collected-invoice refusal, and the listener issues nothing (FD-13)', function () {
    $order = Correcting::order([['Large vase', 'VASE-1', 1, '800.00']], '21.000', '32.00');
    $invoice = Correcting::invoice($order, null, true);

    Correcting::refund($order, 1);

    $fresh = $order->fresh();

    expect($fresh->status)->toBe(OrderStatus::Cancelled)
        ->and($fresh->payment_status)->toBe(PaymentStatus::Refunded)
        ->and(Correcting::correctives($order))->toHaveCount(1)
        ->and($invoice->fresh()->voided_at)->toBeNull()
        ->and(Correcting::figures($order)['debt'])->toBe('0.00')
        ->and(bccomp((string) $fresh->collected_amount, '0.00', 2))->toBe(1);
});

test('T-24: over 30 seeded orders, every refund or cancellation keeps collected <= net invoiced <= billable and uninvoiced <= debt (C-9)', function () {
    mt_srand(107);
    $balance = fn (Order $order): array => app(ComputeOrderInvoiceBalance::class)($order->fresh());

    for ($index = 0; $index < 30; $index++) {
        $taxRate = mt_rand(0, 1) === 1 ? '21.000' : null;
        $shipping = mt_rand(0, 1) === 1 ? '32.00' : '0.00';
        $order = Correcting::order(mt_rand(0, 1) === 1 ? [['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '50.00']] : null, $taxRate, $shipping);

        $parts = mt_rand(1, 3);

        for ($part = 1; $part <= $parts; $part++) {
            $amount = $part === $parts ? null : bcdiv($order->fresh()->billableAmount(), (string) ($parts - $part + 1), 2);
            Correcting::invoice($order, $amount, mt_rand(0, 1) === 1);
        }

        $order = $order->fresh();

        foreach (['refund', 'cancel', 'refund'] as $operation) {
            try {
                if ($operation === 'refund') {
                    Correcting::refund($order, mt_rand(1, 2), mt_rand(0, 1) === 1 && $order->items()->count() > 1 ? 1 : 0);
                } else {
                    Correcting::cancel($order);
                }
            } catch (ValidationException|AuthorizationException|OrderCancellationBlockedException) {
                // A refused operation must leave the figures consistent too.
            }

            $figures = $balance($order);
            $fresh = $order->fresh();
            $collected = (string) $fresh->collected_amount;

            expect(bccomp($collected, '0.00', 2))->toBeGreaterThanOrEqual(0, "order {$index}: collected below zero")
                ->and(bccomp($collected, $figures['netInvoiced'], 2))->toBeLessThanOrEqual(0, "order {$index} after {$operation}: collected above net invoiced");

            if ($fresh->status === OrderStatus::Cancelled) {
                expect($fresh->debt())->toBe('0.00', "order {$index}: cancelled order with debt");

                continue;
            }

            expect(bccomp($figures['netInvoiced'], $figures['billable'], 2))->toBeLessThanOrEqual(0, "order {$index} after {$operation}: net invoiced above billable")
                ->and(bccomp($figures['uninvoiced'], $fresh->debt(), 2))->toBeLessThanOrEqual(0, "order {$index} after {$operation}: uninvoiced above debt");
        }
    }
});
