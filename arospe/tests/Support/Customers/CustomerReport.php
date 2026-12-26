<?php

namespace Tests\Support\Customers;

use App\Actions\Customers\GetCustomerReportSeries;
use App\Actions\Customers\GetCustomerReportSummary;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Story 0111 -- shared fixtures of the customer report tests.
 *
 * A static class, never global functions (a global helper declared by two test files is a fatal
 * redeclare, see tests/Support/Orders/OrdersUi.php). Orders carry an explicit Madrid wall-time
 * `created_at` and an explicit stored `collected_amount`; money is always a string. The caller has
 * seeded the permission catalog.
 */
final class CustomerReport
{
    public const string TZ = 'Europe/Madrid';

    private static int $serial = 0;

    /**
     * Sign in a user holding exactly the given permissions (default: the two the report needs; [] means none).
     *
     * @param  list<string>  $permissions
     */
    public static function manager(array $permissions = ['customers.view', 'orders.view']): User
    {
        $actor = User::factory()->create();
        $actor->givePermissionTo($permissions);
        test()->actingAs($actor);

        return $actor;
    }

    public static function superAdmin(): User
    {
        $actor = User::factory()->create();
        $actor->assignRole('Super Admin');
        test()->actingAs($actor);

        return $actor;
    }

    /**
     * A moment in the application timezone.
     */
    public static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, self::TZ);
    }

    /**
     * One order of the customer. `$collected` defaults to what a legacy-shaped order carries: `total - refunded` once paid
     * or refunded, nothing otherwise.
     */
    public static function order(
        Customer $customer,
        string $createdAt,
        string $total = '100.00',
        OrderStatus $status = OrderStatus::Pending,
        PaymentStatus $payment = PaymentStatus::PendingPayment,
        string $refunded = '0.00',
        ?string $collected = null,
    ): Order {
        $collected ??= in_array($payment, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)
            ? bcsub($total, $refunded, 2)
            : '0.00';

        return Order::factory()->forCustomer($customer)->state([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'subtotal' => $total,
            'total' => $total,
            'status' => $status,
            'payment_status' => $payment,
            'refunded_amount' => $refunded,
            'collected_amount' => $collected,
        ])->create();
    }

    /**
     * The ORDERS-MIX fixture of the story, for the range 2026-05-01 .. 2026-05-31 (Madrid).
     *
     * Counted for `$customer`: A pending uncollected 100.00; B pending partially paid 1000.00 with 600.00 collected; C delivered
     * paid 250.00 (with its payment row); D legacy paid 80.00 (no payment row); E partially refunded, total 100.00 refunded 40.00.
     * Never counted: a cancelled 500.00 with 50.00 collected, another customer's order, a soft-deleted customer's order.
     * Outside the range but owed now: 33.00 on 2026-03-01 and 44.00 on 2026-06-10.
     *
     * @return array{customer: Customer, other: Customer, deleted: Customer, orders: array<string, Order>}
     */
    public static function mix(?Customer $customer = null): array
    {
        $customer ??= Customer::factory()->create();
        $other = Customer::factory()->create();
        $deleted = Customer::factory()->create();

        $orders = [
            'A' => self::order($customer, '2026-05-02 10:00:00', '100.00'),
            'B' => self::order($customer, '2026-05-03 10:00:00', '1000.00', OrderStatus::Pending, PaymentStatus::PartiallyPaid, '0.00', '600.00'),
            'C' => Order::factory()->forCustomer($customer)->paid()->state([
                'created_at' => '2026-05-04 10:00:00', 'updated_at' => '2026-05-04 10:00:00',
                'subtotal' => '250.00', 'total' => '250.00', 'status' => OrderStatus::Delivered,
            ])->create(),
            'D' => self::order($customer, '2026-05-05 10:00:00', '80.00', OrderStatus::Delivered, PaymentStatus::Paid),
            'E' => self::order($customer, '2026-05-06 10:00:00', '100.00', OrderStatus::Delivered, PaymentStatus::PartiallyRefunded, '40.00'),
            'cancelled' => self::order($customer, '2026-05-07 10:00:00', '500.00', OrderStatus::Cancelled, PaymentStatus::PendingPayment, '0.00', '50.00'),
            'other' => self::order($other, '2026-05-08 10:00:00', '999.00'),
            'deletedCustomer' => self::order($deleted, '2026-05-09 10:00:00', '777.00'),
            'before' => self::order($customer, '2026-03-01 10:00:00', '33.00'),
            'after' => self::order($customer, '2026-06-10 10:00:00', '44.00'),
        ];

        $deleted->delete();

        return ['customer' => $customer, 'other' => $other, 'deleted' => $deleted, 'orders' => $orders];
    }

    /**
     * What the mix gives for 2026-05-01 .. 2026-05-31, as the summary reports it.
     *
     * @return array<string, mixed>
     */
    public static function mixExpected(): array
    {
        return [
            'orderCount' => 5,
            'totalSpent' => '1490.00',
            'averageSpend' => '298.00',
            'totalCollected' => '990.00',
            'debtInRange' => '500.00',
            'owedNow' => '577.00',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(Customer $customer, ?string $from = null, ?string $to = null, SalesGranularity $granularity = SalesGranularity::Day): array
    {
        return app(GetCustomerReportSummary::class)(
            $customer,
            $from === null ? null : self::day($from),
            $to === null ? null : self::day($to),
            $granularity,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function series(Customer $customer, SalesGranularity $granularity = SalesGranularity::Day, ?string $from = null, ?string $to = null): array
    {
        return app(GetCustomerReportSeries::class)(
            $customer,
            $granularity,
            $from === null ? null : self::day($from),
            $to === null ? null : self::day($to),
        );
    }

    /**
     * Call one of the two actions by name with the same arguments, so a dataset can carry plain strings.
     *
     * @param  'summary'|'series'  $action
     * @return array<string, mixed>
     */
    public static function run(string $action, Customer $customer, ?string $from = null, ?string $to = null, SalesGranularity $granularity = SalesGranularity::Day): array
    {
        return $action === 'summary'
            ? self::summary($customer, $from, $to, $granularity)
            : self::series($customer, $granularity, $from, $to);
    }

    /**
     * Insert many orders of the customer with raw chunked inserts (the factory is far too slow for thousands of rows). Each order
     * is a Delivered, uncollected one of `$total`; `$stepSeconds` moves the n-th one back from `$createdAt`.
     */
    public static function insertOrders(Customer $customer, int $count, string $total = '0.01', string $createdAt = '2026-05-10 12:00:00', int $stepSeconds = 0): void
    {
        $paymentMethodId = PaymentMethod::query()->value('id') ?? PaymentMethod::factory()->create()->getKey();
        $base = CarbonImmutable::parse($createdAt, self::TZ);
        $rows = [];

        for ($n = 0; $n < $count; $n++) {
            $moment = $base->subSeconds($n * $stepSeconds)->format('Y-m-d H:i:s');

            $rows[] = [
                'id' => (string) Str::uuid7(),
                'order_number' => 'BLK-'.str_pad((string) ++self::$serial, 10, '0', STR_PAD_LEFT),
                'customer_id' => $customer->getKey(),
                'status' => OrderStatus::Delivered->value,
                'payment_status' => PaymentStatus::PendingPayment->value,
                'payment_method_id' => $paymentMethodId,
                'subtotal' => $total,
                'tax_amount' => '0.00',
                'shipping_amount' => '0.00',
                'total' => $total,
                'refunded_amount' => '0.00',
                'collected_amount' => '0.00',
                'created_at' => $moment,
                'updated_at' => $moment,
            ];

            if (count($rows) === 1000) {
                DB::table('orders')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table('orders')->insert($rows);
        }
    }
}
