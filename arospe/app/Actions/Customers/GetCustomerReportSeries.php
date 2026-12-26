<?php

namespace App\Actions\Customers;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Actions\Dashboard\ResolveSalesBuckets;
use App\Actions\Orders\ToNumericString;
use App\Enums\OrderStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Story 0111 -- one customer's spent, collected and debt per time bucket of `orders.created_at`,
 * zero-filled, over a date range (default: the last 30 days). The bucket sums equal the summary's totals.
 *
 * Order of operations: authorize `viewReport` (refusals are logged) -> re-read the customer
 * (soft-deleted or missing: ModelNotFoundException) -> resolve and validate the range -> one grouped query.
 * The `DATE_FORMAT` string comes from the closed `SalesGranularity` enum, never from input.
 */
class GetCustomerReportSeries
{
    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
        private readonly ResolveSalesBuckets $resolveSalesBuckets,
        private readonly CustomerReportQuery $reportQuery,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @return array{granularity: SalesGranularity, from: CarbonImmutable, to: CarbonImmutable, totalSpent: string, totalCollected: string, totalDebt: string, points: list<array{bucket: string, label: CarbonImmutable, spent: string, collected: string, debt: string}>}
     */
    public function __invoke(Customer $customer, SalesGranularity $granularity, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $this->logRefusedPrivilegedAttempt->authorize('viewReport', $customer, targetType: 'customer', targetId: $customer->id);

        Customer::query()->findOrFail($customer->id);

        [$from, $to] = $this->reportQuery->resolveRange($from, $to);
        $resolved = ($this->resolveSalesBuckets)($granularity, $from, $to, OrderStatus::defaultDashboardSet());

        $format = $granularity->sqlFormat();

        $rows = $this->reportQuery->base($customer->id, $resolved['start'], $resolved['endExclusive'])
            ->select([
                DB::raw("DATE_FORMAT(created_at, '{$format}') AS bucket"),
                DB::raw('SUM('.CustomerReportQuery::BILLABLE_SQL.') AS spent'),
                DB::raw('SUM(collected_amount) AS collected'),
                DB::raw('SUM('.CustomerReportQuery::DEBT_SQL.') AS debt'),
            ])
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        $points = [];
        $totalSpent = '0.00';
        $totalCollected = '0.00';
        $totalDebt = '0.00';

        foreach ($resolved['buckets'] as $bucket) {
            $row = $rows->get($bucket['bucket']);
            $spent = $this->money($row->spent ?? '0');
            $collected = $this->money($row->collected ?? '0');
            $debt = $this->money($row->debt ?? '0');

            $totalSpent = bcadd($totalSpent, $spent, 2);
            $totalCollected = bcadd($totalCollected, $collected, 2);
            $totalDebt = bcadd($totalDebt, $debt, 2);

            $points[] = [
                'bucket' => $bucket['bucket'],
                'label' => $bucket['label'],
                'spent' => $spent,
                'collected' => $collected,
                'debt' => $debt,
            ];
        }

        return [
            'granularity' => $granularity,
            'from' => $resolved['start'],
            'to' => $resolved['endExclusive']->subDay()->startOfDay(),
            'totalSpent' => $totalSpent,
            'totalCollected' => $totalCollected,
            'totalDebt' => $totalDebt,
            'points' => $points,
        ];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        return bcadd(($this->toNumericString)((string) $value), '0', 2);
    }
}
