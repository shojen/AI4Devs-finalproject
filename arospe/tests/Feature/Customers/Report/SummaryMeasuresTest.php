<?php

// Story 0111 (T-1..T-5, T-7, T-9, T-10, T-13, T-14, T-15, T-18; FD-5, FD-6, FD-8) -- the figures of
// GetCustomerReportSummary: which orders are counted, the exact money arithmetic, the order list.
// Phase 3 TDD red step: the action does not exist yet.

use App\Actions\Dashboard\ResolveSalesBuckets;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
});

// T-1
it('counts only this customer\'s non-cancelled orders inside the range and sums their billable amounts', function () {
    $mix = Report::mix();

    $summary = Report::summary($mix['customer'], '2026-05-01', '2026-05-31');

    $expected = Report::mixExpected();

    expect($summary['orderCount'])->toBe($expected['orderCount'])
        ->and($summary['totalSpent'])->toBe($expected['totalSpent'])
        ->and($summary['averageSpend'])->toBe($expected['averageSpend'])
        ->and($summary['totalCollected'])->toBe($expected['totalCollected'])
        ->and($summary['debtInRange'])->toBe($expected['debtInRange'])
        ->and(array_column($summary['orders'], 'id'))->toEqualCanonicalizing(
            array_map(fn (Order $order): string => $order->id, array_values(array_intersect_key($mix['orders'], array_flip(['A', 'B', 'C', 'D', 'E'])))),
        );
});

// T-2
it('rounds the average half-up to two decimals in bcmath', function (array $totals, string $expectedAverage, string $expectedTotal) {
    $customer = Customer::factory()->create();

    foreach ($totals as $index => $total) {
        Report::order($customer, '2026-05-10 1'.$index.':00:00', $total);
    }

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['totalSpent'])->toBe($expectedTotal)
        ->and($summary['averageSpend'])->toBe($expectedAverage);
})->with([
    '100.00 over 3 orders' => [['33.33', '33.33', '33.34'], '33.33', '100.00'],
    '100.01 over 3 orders' => [['50.00', '0.01', '50.00'], '33.34', '100.01'],
    '100.01 over exactly 2 orders' => [['100.00', '0.01'], '50.01', '100.01'],
    '0.02 over 3 orders' => [['0.01', '0.01', '0.00'], '0.01', '0.02'],
    '2.00 over 3 orders' => [['1.00', '0.50', '0.50'], '0.67', '2.00'],
    'one order' => [['120.50'], '120.50', '120.50'],
    'two zero-total orders' => [['0.00', '0.00'], '0.00', '0.00'],
]);

it('reports a null average and zero totals when no order is counted, never dividing by zero', function () {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '500.00', OrderStatus::Cancelled);
    Report::order($customer, '2026-01-10 10:00:00', '40.00');

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe(0)
        ->and($summary['averageSpend'])->toBeNull()
        ->and($summary['totalSpent'])->toBe('0.00')
        ->and($summary['totalCollected'])->toBe('0.00')
        ->and($summary['debtInRange'])->toBe('0.00')
        ->and($summary['orders'])->toBe([])
        ->and($summary['ordersTruncated'])->toBeFalse()
        ->and($summary['owedNow'])->toBe('40.00');
});

// T-3
it('owes now the unpaid orders outside the range too, whatever range is asked, and never a cancelled one', function (string $from, string $to) {
    $mix = Report::mix();

    $summary = Report::summary($mix['customer'], $from, $to);

    expect($summary['owedNow'])->toBe(Report::mixExpected()['owedNow']);
})->with([
    'a narrow range' => ['2026-05-02', '2026-05-02'],
    'the mix range' => ['2026-05-01', '2026-05-31'],
    'a range with no order' => ['2025-01-01', '2025-01-31'],
    'a wide range' => ['2026-01-01', '2026-12-31'],
]);

it('keeps the debt of an unpaid order three months back out of the period debt and the order list', function () {
    $customer = Customer::factory()->create();
    $old = Report::order($customer, '2026-02-10 10:00:00', '300.00');
    Report::order($customer, '2026-05-10 10:00:00', '50.00', OrderStatus::Delivered, PaymentStatus::Paid);

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['owedNow'])->toBe('300.00')
        ->and($summary['debtInRange'])->toBe('0.00')
        ->and(array_column($summary['orders'], 'id'))->not->toContain($old->id);
});

// T-4
it('gives each order its debt: max(0, billable - collected)', function (
    string $total,
    OrderStatus $status,
    PaymentStatus $payment,
    string $refunded,
    string $collected,
    string $expectedBillable,
    string $expectedDebt,
) {
    $customer = Customer::factory()->create();
    $order = Report::order($customer, '2026-05-10 10:00:00', $total, $status, $payment, $refunded, $collected);

    $row = Report::summary($customer, '2026-05-01', '2026-05-31')['orders'][0];

    expect($row['billable'])->toBe($expectedBillable)
        ->and($row['debt'])->toBe($expectedDebt)
        ->and($row['debt'])->toBe($order->fresh()->debt());
})->with([
    'partially paid 1000.00 with 600.00' => ['1000.00', OrderStatus::Pending, PaymentStatus::PartiallyPaid, '0.00', '600.00', '1000.00', '400.00'],
    'paid' => ['250.00', OrderStatus::Delivered, PaymentStatus::Paid, '0.00', '250.00', '250.00', '0.00'],
    'legacy paid (backfilled)' => ['80.00', OrderStatus::Delivered, PaymentStatus::Paid, '0.00', '80.00', '80.00', '0.00'],
    'legacy pending owes the billable' => ['120.00', OrderStatus::Pending, PaymentStatus::PendingPayment, '0.00', '0.00', '120.00', '120.00'],
    'partially refunded with 60.00 collected' => ['100.00', OrderStatus::Delivered, PaymentStatus::PartiallyRefunded, '40.00', '60.00', '60.00', '0.00'],
    'partially refunded and nothing collected' => ['100.00', OrderStatus::Delivered, PaymentStatus::PartiallyRefunded, '40.00', '0.00', '60.00', '60.00'],
    'over-collected is clamped to zero' => ['100.00', OrderStatus::Delivered, PaymentStatus::Paid, '0.00', '130.00', '100.00', '0.00'],
]);

// T-5
it('lists each order with its identifying fields, newest first, ties broken by id descending', function () {
    $customer = Customer::factory()->create();
    $oldest = Report::order($customer, '2026-05-01 09:00:00', '10.00');
    $newest = Report::order($customer, '2026-05-20 09:00:00', '20.00', OrderStatus::Delivered, PaymentStatus::Paid);
    $tied = collect(range(1, 4))->map(fn () => Report::order($customer, '2026-05-10 09:00:00', '30.00'));

    $rows = Report::summary($customer, '2026-05-01', '2026-05-31')['orders'];

    $tiedIdsDescending = $tied->map(fn (Order $order): string => $order->id)->sortDesc()->values()->all();

    expect(array_column($rows, 'id'))->toBe([$newest->id, ...$tiedIdsDescending, $oldest->id]);

    $row = $rows[0];

    expect(array_keys($row))->toBe(['id', 'orderNumber', 'createdAt', 'status', 'paymentStatus', 'total', 'billable', 'debt'])
        ->and($row['orderNumber'])->toBe($newest->order_number)
        ->and($row['createdAt'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($row['createdAt']->format('Y-m-d H:i:s'))->toBe('2026-05-20 09:00:00')
        ->and($row['status'])->toBe(OrderStatus::Delivered)
        ->and($row['paymentStatus'])->toBe(PaymentStatus::Paid)
        ->and($row['total'])->toBe('20.00')
        ->and($row['billable'])->toBe('20.00')
        ->and($row['debt'])->toBe('0.00');
});

// T-7
it('keeps total spent minus debt equal to total collected while nothing is over-collected, and shows the anomaly when it is', function () {
    $mix = Report::mix();
    $balanced = Report::summary($mix['customer'], '2026-05-01', '2026-05-31');

    expect(bcsub($balanced['totalSpent'], $balanced['debtInRange'], 2))->toBe($balanced['totalCollected']);

    $anomaly = Customer::factory()->create();
    Report::order($anomaly, '2026-05-10 10:00:00', '100.00', OrderStatus::Delivered, PaymentStatus::Paid, '0.00', '130.00');

    $broken = Report::summary($anomaly, '2026-05-01', '2026-05-31');

    expect($broken['totalCollected'])->toBe('130.00')
        ->and($broken['debtInRange'])->toBe('0.00')
        ->and(bcsub($broken['totalSpent'], $broken['debtInRange'], 2))->not->toBe($broken['totalCollected']);
});

// T-9
it('caps the list at the 200 newest orders and flags truncation, with figures over every counted order', function (int $count, bool $truncated) {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, $count, '1.00', '2026-05-30 12:00:00', 60);

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe($count)
        ->and($summary['orders'])->toHaveCount(min($count, 200))
        ->and($summary['ordersTruncated'])->toBe($truncated)
        ->and($summary['totalSpent'])->toBe(number_format($count, 2, '.', ''))
        ->and($summary['debtInRange'])->toBe(number_format($count, 2, '.', ''));

    $newest = Order::query()->where('customer_id', $customer->id)->orderByDesc('created_at')->orderByDesc('id')->limit(200)->pluck('id')->all();

    expect(array_column($summary['orders'], 'id'))->toBe($newest);
})->with([
    '200 orders are not truncated' => [200, false],
    '201 orders drop the oldest' => [201, true],
]);

// T-10
it('serves a holder of both permissions and a Super Admin, returning only scalars, arrays, immutable dates and backed enums', function (string $who) {
    $mix = Report::mix();
    $who === 'super' ? Report::superAdmin() : Report::manager();

    $summary = Report::summary($mix['customer'], '2026-05-01', '2026-05-31');

    expect(array_keys($summary))->toBe(['from', 'to', 'orderCount', 'totalSpent', 'averageSpend', 'totalCollected', 'debtInRange', 'owedNow', 'orders', 'ordersTruncated'])
        ->and($summary['from'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($summary['orderCount'])->toBeInt()
        ->and($summary['totalSpent'])->toMatch('/^\d+\.\d{2}$/')
        ->and($summary['ordersTruncated'])->toBeBool();

    $objects = [];
    array_walk_recursive($summary, function (mixed $value) use (&$objects): void {
        if (is_object($value)) {
            $objects[] = $value::class;
        }
    });

    foreach ($objects as $class) {
        expect(is_a($class, CarbonImmutable::class, true) || is_a($class, BackedEnum::class, true))->toBeTrue("unexpected object {$class}");
    }

    expect($summary['orders'])->not->toBeEmpty();
})->with(['manager with both permissions' => ['manager'], 'super admin' => ['super']]);

// T-13
it('sums money exactly', function (array $totals, string $expectedTotal) {
    $customer = Customer::factory()->create();

    foreach ($totals as $index => $total) {
        Report::order($customer, '2026-05-10 1'.$index.':00:00', $total);
    }

    expect(Report::summary($customer, '2026-05-01', '2026-05-31')['totalSpent'])->toBe($expectedTotal);
})->with([
    'the column maximum with small orders' => [['99999999.99', '0.01', '0.10'], '100000000.10'],
    '0.10 + 0.20' => [['0.10', '0.20'], '0.30'],
]);

it('sums 10,000 orders of 0.01 to exactly 100.00', function () {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, 10_000, '0.01');

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe(10_000)
        ->and($summary['totalSpent'])->toBe('100.00')
        ->and($summary['averageSpend'])->toBe('0.01')
        ->and($summary['debtInRange'])->toBe('100.00')
        ->and($summary['orders'])->toHaveCount(200)
        ->and($summary['ordersTruncated'])->toBeTrue();
});

// T-14
it('counts an order of every status except Cancelled', function () {
    $customer = Customer::factory()->create();

    foreach (OrderStatus::cases() as $status) {
        Report::order($customer, '2026-05-10 10:00:00', '10.00', $status);
    }

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe(count(OrderStatus::cases()) - 1)
        ->and(array_unique(array_map(fn (array $row): string => $row['status']->value, $summary['orders'])))
        ->not->toContain(OrderStatus::Cancelled->value);
});

it('hands the range validator every status but Cancelled, derived from the enum cases', function (string $action) {
    $received = new ArrayObject;

    app()->bind(ResolveSalesBuckets::class, fn () => new class($received) extends ResolveSalesBuckets
    {
        public function __construct(private ArrayObject $received) {}

        public function __invoke(SalesGranularity $granularity, CarbonInterface $from, CarbonInterface $to, ?array $statuses): array
        {
            $this->received['statuses'] = $statuses;

            return parent::__invoke($granularity, $from, $to, $statuses);
        }
    });

    Report::run($action, Customer::factory()->create(), '2026-05-01', '2026-05-02');

    $expected = array_values(array_filter(OrderStatus::cases(), fn (OrderStatus $status): bool => $status !== OrderStatus::Cancelled));

    expect($received['statuses'])->toBe($expected);
})->with(['summary' => ['summary'], 'series' => ['series']]);

// T-15
it('excludes an auto-cancelled refunded order and keeps only the remainder of a non-cancelled refunded one', function () {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '100.00', OrderStatus::Cancelled, PaymentStatus::Refunded, '100.00', '0.00');
    Report::order($customer, '2026-05-11 10:00:00', '1000.00', OrderStatus::Delivered, PaymentStatus::Refunded, '950.00', '50.00');

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe(1)
        ->and($summary['totalSpent'])->toBe('50.00')
        ->and($summary['totalCollected'])->toBe('50.00')
        ->and($summary['debtInRange'])->toBe('0.00')
        ->and($summary['orders'][0]['billable'])->toBe('50.00')
        ->and($summary['orders'][0]['debt'])->toBe('0.00');
});

// T-18
it('keeps two customers with identical orders apart', function () {
    $first = Customer::factory()->create();
    $second = Customer::factory()->create();

    foreach ([$first, $second] as $customer) {
        Report::order($customer, '2026-05-10 10:00:00', '100.00');
        Report::order($customer, '2026-05-11 10:00:00', '50.00', OrderStatus::Delivered, PaymentStatus::Paid);
    }

    foreach ([$first, $second] as $customer) {
        $summary = Report::summary($customer, '2026-05-01', '2026-05-31');
        $ownIds = Order::query()->where('customer_id', $customer->id)->pluck('id')->all();

        expect($summary['orderCount'])->toBe(2)
            ->and($summary['totalSpent'])->toBe('150.00')
            ->and($summary['owedNow'])->toBe('100.00')
            ->and(array_column($summary['orders'], 'id'))->toEqualCanonicalizing($ownIds);
    }
});
