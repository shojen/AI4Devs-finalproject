<?php

// Story 0108 (T-17, T-20; FD-7, Phase 2 correction 4) -- regeneration is all-or-nothing (every number is consumed in one transaction,
// so any failure un-consumes all of them and restores the mark), and issues its statements in the documented lock order: orders,
// settings FOR SHARE, both sequences, then the invoices locking read by id, then the inserts.

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    $this->actor = Regenerating::regenerator();
    expect(class_exists(RegenerateOrderInvoices::class))->toBeTrue();
});

/**
 * Break the regeneration the way the case names; returns the message the caller must receive, or null when the failure is a
 * plain RuntimeException "forced failure".
 */
function breakRegenerationAt(string $case): ?string
{
    $failOnInsert = function (int $nth): void {
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts, $nth): void {
            if (str_starts_with(strtolower($query->sql), 'insert into `invoices`') && ++$inserts === $nth) {
                throw new RuntimeException('forced failure');
            }
        });
    };

    switch ($case) {
        case 'after the first corrective':
            $failOnInsert(2);

            return null;
        case 'after the last corrective':
            $failOnInsert(3);

            return null;
        case 'remainder invoice':
            $failOnInsert(4);

            return null;
        case 'clearing the mark':
            DB::listen(function ($query): void {
                if (str_starts_with(strtolower($query->sql), 'update `orders`') && str_contains(strtolower($query->sql), '`invoice_out_of_date_at`')) {
                    throw new RuntimeException('forced failure');
                }
            });

            return null;
        case 'collection sync':
            DB::listen(function ($query): void {
                if (str_starts_with(strtolower($query->sql), 'update `orders`') && str_contains(strtolower($query->sql), '`collected_amount`')) {
                    throw new RuntimeException('forced failure');
                }
            });

            return null;
        case 'number collision':
            Invoice::factory()->standard()->forOrder(Invoicing::order())->create(['number' => 'r2026-00001']);

            return __('invoices.errors.number_collision');
        case 'corrective counter overflow':
            Numbering::arrange(InvoiceType::Corrective, 4294967295, 2026);

            return __('invoice-settings.numbering.overflow');
        case 'standard counter overflow':
            Numbering::arrange(InvoiceType::Standard, 4294967295, 2026);

            return __('invoice-settings.numbering.overflow');
    }

    return null;
}

test('a regeneration that fails at any step rolls everything back: no invoice, no void, both counters unchanged, the mark still set (T-17)', function (string $case) {
    [$order, $first, $second] = Regenerating::workedExample();

    if ($case === 'collection sync') {
        // A stale stored amount makes the sync really write.
        $order->forceFill(['collected_amount' => '10.00'])->save();
    }

    $expected = breakRegenerationAt($case);
    $world = Correcting::world();

    $call = fn () => Regenerating::run($order);

    if ($expected === null) {
        expect($call)->toThrow(RuntimeException::class, 'forced failure');
    } else {
        $errors = Collecting::errors($call);

        expect($errors)->not->toBe([])
            ->and(array_merge(...array_values($errors)))->toContain($expected);
    }

    expect(Correcting::world())->toBe($world)
        ->and($order->fresh()->invoice_out_of_date_at)->not->toBeNull()
        ->and($first->fresh()->voided_at)->toBeNull()
        ->and($second->fresh()->voided_at)->toBeNull();
})->with([
    'after the first corrective', 'after the last corrective', 'remainder invoice', 'clearing the mark',
    'collection sync', 'number collision', 'corrective counter overflow', 'standard counter overflow',
]);

/**
 * The ordered tags of the locking reads and invoice inserts a call issues.
 *
 * @return list<string>
 */
function regenerationLockTags(Closure $callback): array
{
    $tags = [];

    foreach (Correcting::statements($callback) as $sql) {
        $tag = match (true) {
            Correcting::locks($sql, 'orders') => 'orders',
            Correcting::locks($sql, 'invoice_settings') => 'settings',
            Correcting::locks($sql, 'invoice_sequences') => 'sequences',
            Correcting::locks($sql, 'invoices') => 'invoices-lock',
            str_starts_with($sql, 'insert into `invoices`') => 'invoices-insert',
            default => null,
        };

        if ($tag !== null) {
            $tags[] = $tag;
        }
    }

    return $tags;
}

test('statements are issued in the lock order: orders, settings FOR SHARE, both sequences in one read, the invoices locking read, then the inserts (T-20)', function () {
    [$order] = Regenerating::workedExample();
    $fresh = $order->fresh();

    $tags = regenerationLockTags(fn () => app(RegenerateOrderInvoices::class)($fresh));
    $first = fn (string $tag): int|false => array_search($tag, $tags, true);

    expect($first('orders'))->toBe(0)
        ->and($first('settings'))->toBeGreaterThan($first('orders'))
        ->and($first('sequences'))->toBeGreaterThan($first('settings'))
        ->and($first('invoices-lock'))->toBeGreaterThan($first('sequences'))
        ->and($first('invoices-insert'))->toBeGreaterThan($first('invoices-lock'))
        ->and(array_keys($tags, 'sequences', true))->toHaveCount(1);
});

test('the sequence rows are locked by one ORDER BY series read, so the corrective series is always first (T-20)', function () {
    [$order] = Regenerating::workedExample();
    $fresh = $order->fresh();

    $locks = array_values(array_filter(
        Correcting::statements(fn () => app(RegenerateOrderInvoices::class)($fresh)),
        fn (string $sql): bool => Correcting::locks($sql, 'invoice_sequences'),
    ));

    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toContain('in (?, ?)')->toContain('order by `series`');
});

test('the numbers of one regeneration are consumed inside a single transaction owned by the action (T-17)', function () {
    $contents = file_get_contents(app_path('Actions/Invoices/RegenerateOrderInvoices.php'));

    expect(substr_count($contents, 'DB::transaction('))->toBe(1);
});
