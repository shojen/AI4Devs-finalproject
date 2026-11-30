<?php

namespace Tests\Support\Orders;

use App\Actions\Orders\MarkOrderAsPaid;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use ArrayObject;
use Closure;
use Database\Seeders\StoreLanguageSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;

/**
 * Story 0106a -- shared fixtures of the "Mark as paid" invoice-shortcut tests.
 *
 * The ten starting situations of the story are built here once (`situation()`); every one is a
 * 1000.00 order (base 800.00, tax 168.00, shipping 32.00, one line) in the state the story names.
 * Marking a situation that needs an invoice issues one, so `prepare()` arranges complete issuer
 * settings and the default store language, and the default actor holds every permission the
 * shortcut can need (`orders.edit`, `invoices.collect`, `invoices.create`).
 */
final class Shortcut
{
    /**
     * Seed-dependent arrangement: the caller has already seeded the permission catalog.
     */
    public static function prepare(): void
    {
        test()->seed(StoreLanguageSeeder::class);
        Invoicing::defaultStoreLanguage('en');
        test()->travelTo(Numbering::at('2026-06-15 10:00:00'));
        Invoicing::settings();
    }

    /**
     * Sign in a non-Super-Admin holding the given permissions (default: all the shortcut needs).
     */
    public static function actor(string ...$permissions): User
    {
        return Numbering::actingWith(...($permissions === [] ? ['orders.view', 'orders.edit', 'invoices.collect', 'invoices.create'] : $permissions));
    }

    /**
     * One of the ten starting situations, re-read from the database.
     *
     * 1 no invoice, pending | 2 partly invoiced (600.00 uncollected, 400.00 not invoiced) |
     * 3 fully invoiced in two invoices (600.00 + 400.00), nothing collected | 4 fully invoiced,
     * 600.00 collected and 400.00 not | 5 fully collected | 6 legacy paid, no invoice |
     * 7 cancelled | 8 partially refunded with debt (900.00 invoiced, nothing collected) |
     * 9 invoiced and out of date | 10 pending with 100.00 refunded and no invoice.
     */
    public static function situation(int $situation): Order
    {
        $order = match ($situation) {
            6 => Invoicing::thousandOrder(['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']),
            7 => Invoicing::thousandOrder(['status' => OrderStatus::Cancelled]),
            8 => Invoicing::thousandOrder(['payment_status' => PaymentStatus::PartiallyRefunded, 'refunded_amount' => '100.00']),
            10 => Invoicing::thousandOrder(['refunded_amount' => '100.00']),
            default => Invoicing::thousandOrder(),
        };

        match ($situation) {
            2 => Collecting::invoice($order, '600.00'),
            3 => [Collecting::invoice($order, '600.00'), Collecting::invoice($order, '400.00')],
            4 => [Collecting::invoice($order, '600.00', true), Collecting::invoice($order, '400.00')],
            5 => Collecting::invoice($order, '1000.00', true),
            8 => Collecting::invoice($order, '900.00'),
            9 => Collecting::invoice($order, '1000.00'),
            default => null,
        };

        if ($situation === 4 || $situation === 5) {
            Collecting::sync($order);
        }

        if ($situation === 9) {
            $order->forceFill(['invoice_out_of_date_at' => now()])->save();
        }

        return $order->fresh();
    }

    /**
     * Situation 10 with every line fully refunded and only the 32.00 shipping left billable.
     */
    public static function situationTenFullyRefunded(): Order
    {
        $order = Invoicing::thousandOrder(['refunded_amount' => '968.00']);
        DB::table('order_items')->where('order_id', $order->id)->update(['refunded_quantity' => 1]);

        return $order->fresh();
    }

    /**
     * The shortcut with the bank-transfer method and the Transfer type unless told otherwise.
     */
    public static function run(Order $order, ?PaymentMethod $method = null, OrderPaymentType $type = OrderPaymentType::Transfer): Order
    {
        return app(MarkOrderAsPaid::class)($order, $method ?? Collecting::method(), $type);
    }

    /**
     * The order's invoices, oldest first, with their lines.
     *
     * @return list<Invoice>
     */
    public static function invoices(Order $order): array
    {
        return Invoice::query()->where('order_id', $order->getKey())->with('lines')->orderBy('sequence_number')->orderBy('id')->get()->all();
    }

    /**
     * The order's standard invoices as plain rows (for "left untouched" comparisons).
     *
     * @return list<array<string, mixed>>
     */
    public static function invoiceRows(Order $order): array
    {
        return DB::table('invoices')->where('order_id', $order->getKey())->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    /**
     * The number of rows of `order_payments` of the order.
     */
    public static function legacyPayments(Order $order): int
    {
        return DB::table('order_payments')->where('order_id', $order->getKey())->count();
    }

    /**
     * Register a one-shot hook that runs `$effect` the first time `markPaid` is authorised, playing
     * "another writer" between the caller's read of the order and the action's lock. The returned
     * object's `fired` counts the runs; tests assert it is exactly 1 so the hook cannot rot silently.
     *
     * @param  Closure(): void  $effect
     */
    public static function interleave(Closure $effect): ArrayObject
    {
        $state = new ArrayObject(['fired' => 0]);

        Gate::after(function ($user, string $ability) use ($effect, $state): void {
            if ($ability !== 'markPaid' || $state['fired'] > 0) {
                return;
            }

            $state['fired']++;
            $effect();
        });

        return $state;
    }

    /**
     * Every SQL statement a callback runs, lower-cased, in order.
     *
     * @param  Closure(): mixed  $callback
     * @return list<string>
     */
    public static function statements(Closure $callback): array
    {
        $statements = [];

        DB::listen(function ($query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $callback();

        return $statements;
    }

    /**
     * The standard series snapshot, shorthand for the "no number was consumed" assertions.
     *
     * @return array<string, array{last_number: int, last_year: int|null, last_issued_at: int|null}>
     */
    public static function counters(): array
    {
        return Numbering::snapshot();
    }

    /**
     * The standard series enum, so test files need not import it for a single arrangement.
     */
    public static function standardSeries(): InvoiceType
    {
        return InvoiceType::Standard;
    }
}
