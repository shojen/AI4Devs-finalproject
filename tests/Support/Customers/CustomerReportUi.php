<?php

namespace Tests\Support\Customers;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Customers\Report;
use App\Livewire\Customers\ReportChart;
use App\Models\Customer;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Dashboard\DashboardUi;

/**
 * Story 0112 -- hook map, fixtures and probes of the customer report screen.
 *
 * The hook names used here are the contract of the views: report-customer-{id}, customer-report-link,
 * report-subtitle, report-granularity, report-preset-{key}, report-range-{from|to|apply|error},
 * report-kpi-{orders|spent|collected|average|debt|debt-range}, report-chart-{canvas|empty|data},
 * report-chart-row-{bucket}, report-orders-table, report-orders-row-{id}, report-orders-truncated,
 * report-no-orders, report-summary.
 */
final class CustomerReportUi
{
    /**
     * Freeze "now" at noon, Madrid (the story's reference day is 2026-11-15).
     */
    public static function today(string $date = '2026-11-15'): CarbonImmutable
    {
        $now = CarbonImmutable::parse($date.' 12:00:00', CustomerReport::TZ);
        test()->travelTo($now);

        return $now;
    }

    /**
     * The report with its chart child rendered inline.
     *
     * @param  array<string, mixed>  $query
     */
    public static function component(Customer $customer, array $query = []): Testable
    {
        return Livewire::withoutLazyLoading()->withQueryParams($query)->test(Report::class, ['customer' => $customer]);
    }

    public static function chart(Customer $customer, string $from = '', string $to = '', string $granularity = 'day', bool $hasOrders = true): Testable
    {
        return Livewire::withoutLazyLoading()->test(ReportChart::class, [
            'customerId' => $customer->id,
            'from' => $from,
            'to' => $to,
            'granularity' => $granularity,
            'hasOrders' => $hasOrders,
        ]);
    }

    /**
     * Three orders in the last 30 days (paid, unpaid, partially paid) and an unpaid one from September.
     *
     * @return array{customer: Customer, orders: array<string, Order>}
     */
    public static function fixture(): array
    {
        $customer = Customer::factory()->create(['name' => 'Lucía Marín']);

        return ['customer' => $customer, 'orders' => [
            'paid' => CustomerReport::order($customer, '2026-11-10 10:00:00', '100.00', OrderStatus::Delivered, PaymentStatus::Paid),
            'unpaid' => CustomerReport::order($customer, '2026-11-12 10:00:00', '60.00'),
            'partial' => CustomerReport::order($customer, '2026-11-13 10:00:00', '200.00', OrderStatus::Processing, PaymentStatus::PartiallyPaid, '0.00', '50.00'),
            'old' => CustomerReport::order($customer, '2026-09-01 10:00:00', '40.00'),
        ]];
    }

    /**
     * @return array<string, string>
     */
    public static function tiles(string $html): array
    {
        $tiles = [];

        foreach (['orders', 'spent', 'collected', 'average', 'debt', 'debt-range'] as $tile) {
            $tiles[$tile] = DashboardUi::text($html, "report-kpi-{$tile}");
        }

        return $tiles;
    }

    /**
     * The chart's text twin: bucket => [label, spent, collected, debt].
     *
     * @return array<string, list<string>>
     */
    public static function chartRows(string $html): array
    {
        $rows = [];

        foreach (DashboardUi::hooksStartingWith($html, 'report-chart-row-') as $hook) {
            preg_match('/<tr[^>]*data-test="'.$hook.'"[^>]*>(.*?)<\/tr>/s', $html, $row);
            preg_match_all('/<t[hd][^>]*>(.*?)<\/t[hd]>/s', $row[1] ?? '', $cells);
            $rows[substr($hook, strlen('report-chart-row-'))] = array_map(fn (string $cell): string => trim(strip_tags($cell)), $cells[1]);
        }

        return $rows;
    }

    /**
     * The chart payload the script reads.
     *
     * @return array<string, mixed>
     */
    public static function config(string $html): array
    {
        preg_match('/data-config="([^"]*)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1] ?? 'null', ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    public static function orderIds(string $html): array
    {
        return array_map(
            fn (string $hook): string => substr($hook, strlen('report-orders-row-')),
            DashboardUi::hooksStartingWith($html, 'report-orders-row-'),
        );
    }

    /**
     * The badges of one order row, in cell order (order status, then payment status).
     *
     * @return list<array{colour: ?string, label: string}>
     */
    public static function rowBadges(string $html, Order $order): array
    {
        $row = strstr((string) strstr($html, 'data-test="report-orders-row-'.$order->id.'"'), '</tr>', true);
        preg_match_all('/<div([^>]*\bdata-flux-badge\b[^>]*)>(.*?)<\/div>/is', (string) $row, $badges, PREG_SET_ORDER);

        return array_map(fn (array $badge): array => [
            'colour' => preg_match('/(?<![\w:-])text-([a-z]+)-\d{3}/', $badge[1], $colour) === 1 ? $colour[1] : null,
            'label' => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($badge[2]), ENT_QUOTES))),
        ], $badges);
    }
}
