<?php

namespace App\Actions\Customers;

use App\Enums\OrderStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Story 0111 -- the one definition of the customer report's counted orders, its money fragments and
 * its default range. Authorizes nothing: only the two report actions use it, after they authorize.
 *
 * Counted order = an order of the customer that is not cancelled. No input is ever interpolated:
 * the customer and the cancelled status are bound, the SQL fragments are constants.
 */
class CustomerReportQuery
{
    /** `total - refunded_amount` (Order::billableAmount(); cancelled orders are never counted). */
    public const string BILLABLE_SQL = '(total - refunded_amount)';

    /** `max(0, billable - collected_amount)` (Order::debt()). */
    public const string DEBT_SQL = 'GREATEST(total - refunded_amount - collected_amount, 0)';

    /**
     * Every counted order of the customer, whatever its date.
     */
    public function counted(string $customerId): Builder
    {
        return DB::table('orders')
            ->where('customer_id', $customerId)
            ->where('status', '<>', OrderStatus::Cancelled->value);
    }

    /**
     * The counted orders created in the half-open range `[start, endExclusive)`.
     */
    public function base(string $customerId, CarbonImmutable $start, CarbonImmutable $endExclusive): Builder
    {
        return $this->counted($customerId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $endExclusive);
    }

    /**
     * Both bounds or none: none is the last 30 days ending today in the application timezone.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     *
     * @throws ValidationException when exactly one bound is given
     */
    public function resolveRange(?CarbonInterface $from, ?CarbonInterface $to): array
    {
        if ($from === null && $to === null) {
            $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

            return [$today->subDays(29), $today];
        }

        if ($from === null || $to === null) {
            throw ValidationException::withMessages(['range' => __('customers.report.errors.range_both_bounds')]);
        }

        return [$from, $to];
    }
}
