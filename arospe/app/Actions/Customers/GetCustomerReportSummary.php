<?php

namespace App\Actions\Customers;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Actions\Dashboard\ResolveSalesBuckets;
use App\Actions\Orders\ToNumericString;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Story 0111 -- the figures of one customer's report for a date range (default: the last 30 days).
 *
 * Order of operations: authorize `viewReport` (refusals are logged) -> re-read the customer
 * (soft-deleted or missing: ModelNotFoundException) -> resolve and validate the range -> query.
 * `$granularity` only selects the bucket cap, so this action and the series accept the same ranges.
 *
 * `orderCount`, the totals and the average cover every counted order; the list holds the 200 newest.
 * `owedNow` ignores the range. Money is returned as two-decimal strings.
 */
class GetCustomerReportSummary
{
    private const int LIST_LIMIT = 200;

    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
        private readonly ResolveSalesBuckets $resolveSalesBuckets,
        private readonly CustomerReportQuery $reportQuery,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @return array{from: CarbonImmutable, to: CarbonImmutable, orderCount: int, totalSpent: string, averageSpend: ?string, totalCollected: string, debtInRange: string, owedNow: string, orders: list<array{id: string, orderNumber: string, createdAt: CarbonImmutable, status: OrderStatus, paymentStatus: PaymentStatus, total: string, billable: string, debt: string}>, ordersTruncated: bool}
     */
    public function __invoke(Customer $customer, ?CarbonInterface $from = null, ?CarbonInterface $to = null, SalesGranularity $granularity = SalesGranularity::Day): array
    {
        $this->logRefusedPrivilegedAttempt->authorize('viewReport', $customer, targetType: 'customer', targetId: $customer->id);

        Customer::query()->findOrFail($customer->id);

        [$from, $to] = $this->reportQuery->resolveRange($from, $to);
        $resolved = ($this->resolveSalesBuckets)($granularity, $from, $to, OrderStatus::defaultDashboardSet());
        $start = $resolved['start'];
        $endExclusive = $resolved['endExclusive'];

        $inRange = 'CASE WHEN created_at >= ? AND created_at < ? THEN %s ELSE 0 END';
        $bindings = [$start, $endExclusive];

        $totals = $this->reportQuery->counted($customer->id)
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS order_count, '
                .'SUM('.sprintf($inRange, CustomerReportQuery::BILLABLE_SQL).') AS spent, '
                .'SUM('.sprintf($inRange, 'collected_amount').') AS collected, '
                .'SUM('.sprintf($inRange, CustomerReportQuery::DEBT_SQL).') AS debt, '
                .'SUM('.CustomerReportQuery::DEBT_SQL.') AS owed_now',
                [...$bindings, ...$bindings, ...$bindings, ...$bindings],
            )
            ->first();

        $rows = $this->reportQuery->base($customer->id, $start, $endExclusive)
            ->select(['id', 'order_number', 'created_at', 'status', 'payment_status', 'total', 'refunded_amount', 'collected_amount'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT + 1)
            ->get();

        $orderCount = (int) ($totals->order_count ?? 0);
        $totalSpent = $this->money($totals->spent ?? '0');

        $orders = [];

        foreach ($rows->take(self::LIST_LIMIT) as $row) {
            $billable = bcsub($this->money($row->total), $this->money($row->refunded_amount), 2);
            $debt = bcsub($billable, $this->money($row->collected_amount), 2);

            $orders[] = [
                'id' => (string) $row->id,
                'orderNumber' => (string) $row->order_number,
                'createdAt' => CarbonImmutable::parse((string) $row->created_at, config('app.timezone')),
                'status' => OrderStatus::from($row->status),
                'paymentStatus' => PaymentStatus::from($row->payment_status),
                'total' => $this->money($row->total),
                'billable' => $billable,
                'debt' => bccomp($debt, '0.00', 2) < 0 ? '0.00' : $debt,
            ];
        }

        return [
            'from' => $start,
            'to' => $endExclusive->subDay()->startOfDay(),
            'orderCount' => $orderCount,
            'totalSpent' => $totalSpent,
            'averageSpend' => $orderCount === 0 ? null : $this->average($totalSpent, $orderCount),
            'totalCollected' => $this->money($totals->collected ?? '0'),
            'debtInRange' => $this->money($totals->debt ?? '0'),
            'owedNow' => $this->money($totals->owed_now ?? '0'),
            'orders' => $orders,
            'ordersTruncated' => $rows->count() > self::LIST_LIMIT,
        ];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        return bcadd(($this->toNumericString)((string) $value), '0', 2);
    }

    /**
     * Half-up to two decimals: floor((2 * cents + n) / (2 * n)) cents.
     *
     * @param  numeric-string  $totalSpent
     */
    private function average(string $totalSpent, int $orderCount): string
    {
        $cents = bcmul($totalSpent, '100', 0);
        $rounded = bcdiv(bcadd(bcmul($cents, '2', 0), (string) $orderCount, 0), (string) ($orderCount * 2), 0);

        return bcdiv($rounded, '100', 2);
    }
}
