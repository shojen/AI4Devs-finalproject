<?php

namespace Tests\Support\Invoices;

use App\Livewire\Orders\Show;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\MarkAsPaidUi;

/**
 * Story 0109b -- shared fixtures and probes of the order detail invoices panel tests.
 *
 * Every actor is a NON-Super-Admin holding `orders.view` plus the given permissions (a Super Admin
 * makes "absent" and "disabled" assertions false negatives). Probes work on RENDERED html by data-test
 * hook. The panel may render a row twice (table from `md`, cards below), so a row probe starts at the
 * FIRST occurrence of the hook and runs to the next row (or the end of the document).
 */
final class InvoicesPanel
{
    /**
     * @param  array<int, string>  $permissions
     */
    public static function actor(array $permissions = ['invoices.view'], string $locale = 'en'): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $actor = MarkAsPaidUi::actor(array_merge(['orders.view'], $permissions), $locale);
        test()->actingAs($actor);

        return $actor;
    }

    public static function open(Order $order): Testable
    {
        return Livewire::test(Show::class, ['order' => $order]);
    }

    /**
     * The `invoicing` computed (DescribeOrderInvoicing) of the mounted component.
     *
     * @return array<string, mixed>
     */
    public static function invoicing(Testable $component): array
    {
        return $component->instance()->invoicing;
    }

    /**
     * The describer row of one invoice.
     *
     * @return array<string, mixed>
     */
    public static function rowOf(Testable $component, Invoice $invoice): array
    {
        return collect(self::invoicing($component)['invoices'])->firstWhere('id', $invoice->id);
    }

    /**
     * The html of one invoice row, or '' when absent.
     */
    public static function row(string $html, string $invoiceId): string
    {
        $start = strpos($html, 'data-test="invoice-row-'.$invoiceId.'"');

        if ($start === false) {
            return '';
        }

        $next = strpos($html, 'data-test="invoice-row-', $start + 10);

        return substr($html, $start, ($next === false ? strlen($html) : $next) - $start);
    }

    /**
     * The whitespace-normalised text of the first button or link carrying the hook, or null when absent.
     */
    public static function buttonText(string $html, string $hook): ?string
    {
        if (! preg_match('/data-test="'.preg_quote($hook, '/').'"[^>]*>(.*?)<\/(?:button|a)>/s', $html, $matches)) {
            return null;
        }

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($matches[1]), ENT_QUOTES)));
    }

    /**
     * The toasts the last request dispatched: variant => list of texts.
     *
     * @return array<string, list<string>>
     */
    public static function toasts(Testable $component): array
    {
        $toasts = [];

        foreach ((array) data_get($component->effects, 'dispatches', []) as $event) {
            if (($event['name'] ?? null) === 'toast-show') {
                $toasts[(string) data_get($event, 'params.dataset.variant')][] = (string) data_get($event, 'params.slots.text');
            }
        }

        return $toasts;
    }

    /**
     * The first toast text of a variant, or null when none was dispatched.
     */
    public static function toast(Testable $component, string $variant): ?string
    {
        return self::toasts($component)[$variant][0] ?? null;
    }

    /**
     * Seed the per-order send counter the way five recorded sends would.
     */
    public static function throttle(Order $order): void
    {
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('invoice-send:order:'.$order->id, 3600);
        }
    }

    /**
     * The story's order: 1000.00 with a collected 600.00 invoice (sent) and an uncollected 400.00 one.
     *
     * @return array{0: Order, 1: Invoice, 2: Invoice}
     */
    public static function partlyCollected(): array
    {
        $order = Invoicing::thousandOrder();
        $collected = Collecting::invoice($order, '600.00', true);
        $open = Collecting::invoice($order, '400.00');
        Collecting::sync($order);

        return [$order->fresh(), $collected, $open];
    }

    /**
     * The payment method collections are recorded with (created when missing).
     */
    public static function method(): PaymentMethod
    {
        return Collecting::method();
    }
}
