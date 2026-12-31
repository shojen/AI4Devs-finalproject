<?php

namespace Tests\Support\Invoices;

use App\Livewire\Invoices\Index;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\OrdersUi;

/**
 * Story 0110 -- fixtures and probes of the Billing list tests (ListInvoices and the
 * App\Livewire\Invoices\Index component). A static class rather than global Pest helpers: several
 * files of this folder share it and a redeclared global function is a fatal error.
 *
 * Every actor is a NON-Super-Admin holding exactly the given permissions (a Super Admin would turn
 * every "absent" or "disabled" assertion into a false negative).
 */
final class BillingList
{
    /**
     * Seed roles, issuer settings and the store language, fake notifications and the PDF engine.
     */
    public static function prepare(): void
    {
        Delivering::prepare();
    }

    /**
     * Sign in a user holding exactly the given permissions.
     *
     * @param  array<int, string>  $permissions
     */
    public static function actor(array $permissions = ['invoices.view', 'orders.view']): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $actor = OrdersUi::actor($permissions);
        test()->actingAs($actor);

        return $actor;
    }

    /**
     * Sign in a manager who may view and collect invoices (and view orders), and make sure a payment
     * method exists (story 0110a).
     */
    public static function collector(): User
    {
        Collecting::method();

        return self::actor(['invoices.view', 'invoices.collect', 'orders.view']);
    }

    /**
     * The payment method collections are recorded with.
     */
    public static function method(): PaymentMethod
    {
        return Collecting::method();
    }

    /**
     * An uncollected standard invoice of 600.00 on a fresh 1000.00 order.
     */
    public static function uncollected(): Invoice
    {
        return Collecting::invoice(Collecting::order('1000.00'), '600.00')->refresh();
    }

    /**
     * A collected standard invoice of 600.00 on a fresh 1000.00 order whose collection is synced.
     */
    public static function collectedInvoice(): Invoice
    {
        $order = Collecting::order('1000.00');
        $invoice = Collecting::invoice($order, '600.00', true);
        Collecting::sync($order);

        return $invoice->refresh();
    }

    /**
     * A standard invoice (own order unless given), no lines: enough for the list.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function standard(array $overrides = [], ?Order $order = null): Invoice
    {
        $factory = Invoice::factory();

        if ($order instanceof Order) {
            $factory = $factory->forOrder($order);
        }

        return $factory->create($overrides)->refresh();
    }

    /**
     * A corrective of the invoice.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function corrective(Invoice $of, array $overrides = []): Invoice
    {
        return Invoice::factory()->corrective($of)->create($overrides)->refresh();
    }

    /**
     * The invoice ids of the page the component renders, in order.
     *
     * @return list<string>
     */
    public static function ids(Testable $component): array
    {
        return array_values(array_map(
            fn (array $row): string => $row['id'],
            $component->instance()->invoices->items(),
        ));
    }

    /**
     * The invoice ids a set of filters lists, through the component's URL state.
     *
     * @param  array<string, mixed>  $params  `type`, `state`, `collected`, `from`, `to`, `q`, `page`
     * @return list<string>
     */
    public static function idsFiltered(array $params): array
    {
        return self::ids(Livewire::withQueryParams($params)->test(Index::class));
    }

    /**
     * Whether the html holds the hook.
     */
    public static function has(string $html, string $hook): bool
    {
        return str_contains($html, 'data-test="'.$hook.'"');
    }

    /**
     * The html of one invoice row (its first rendering, table or card), up to the next row; '' when
     * absent. The `invoice-row-actions-slot-{id}` hook is part of the row, not a boundary.
     */
    public static function row(string $html, string $invoiceId): string
    {
        $start = strpos($html, 'data-test="invoice-row-'.$invoiceId.'"');

        if ($start === false) {
            return '';
        }

        $rest = substr($html, $start + 10);
        $end = preg_match('/data-test="invoice-row-[0-9a-f]{8}-[0-9a-f]{4}-/', $rest, $match, PREG_OFFSET_CAPTURE) === 1
            ? $match[0][1]
            : strlen($rest);

        return substr($html, $start, $end + 10);
    }
}
