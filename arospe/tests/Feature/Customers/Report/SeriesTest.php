<?php

// Story 0111 (T-6, T-17, T-22, T-23; FD-6, FD-9) -- the zero-filled chart series of GetCustomerReportSeries:
// per-bucket sums by created_at for Day, Month and Year, partial buckets, parity with the summary and
// with the dashboard's Real income.

use App\Actions\Dashboard\GetSalesSeries;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
});

/**
 * The customer of the series tests: paid 100.00 and unpaid 50.00 in March 2026, partially paid 200.00 (80.00 collected) and a
 * cancelled 10.00 on 2026-05-02, and an unpaid 1000.00 in January 2027.
 */
function seriesCustomer(): Customer
{
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-03-15 10:00:00', '100.00', OrderStatus::Delivered, PaymentStatus::Paid);
    Report::order($customer, '2026-03-20 10:00:00', '50.00');
    Report::order($customer, '2026-05-02 10:00:00', '200.00', OrderStatus::Pending, PaymentStatus::PartiallyPaid, '0.00', '80.00');
    Report::order($customer, '2026-05-02 11:00:00', '10.00', OrderStatus::Cancelled);
    Report::order($customer, '2027-01-10 10:00:00', '1000.00');

    return $customer;
}

// T-6
it('zero-fills every bucket and sums spent, collected and debt per bucket, labelling each by its first day', function (
    SalesGranularity $granularity,
    string $from,
    string $to,
    array $expectedPoints,
    array $expectedTotals,
) {
    $customer = seriesCustomer();

    $series = Report::series($customer, $granularity, $from, $to);

    expect($series['granularity'])->toBe($granularity)
        ->and(array_map(
            fn (array $point): array => [$point['bucket'], $point['label']->format('Y-m-d'), $point['spent'], $point['collected'], $point['debt']],
            $series['points'],
        ))->toBe($expectedPoints)
        ->and([$series['totalSpent'], $series['totalCollected'], $series['totalDebt']])->toBe($expectedTotals);

    expect($series['points'][0]['label'])->toBeInstanceOf(CarbonImmutable::class);

    $summary = Report::summary($customer, $from, $to, $granularity);

    expect($summary['totalSpent'])->toBe($series['totalSpent'])
        ->and($summary['totalCollected'])->toBe($series['totalCollected'])
        ->and($summary['debtInRange'])->toBe($series['totalDebt']);
})->with([
    'day' => [
        SalesGranularity::Day, '2026-05-01', '2026-05-03',
        [
            ['2026-05-01', '2026-05-01', '0.00', '0.00', '0.00'],
            ['2026-05-02', '2026-05-02', '200.00', '80.00', '120.00'],
            ['2026-05-03', '2026-05-03', '0.00', '0.00', '0.00'],
        ],
        ['200.00', '80.00', '120.00'],
    ],
    'month' => [
        SalesGranularity::Month, '2026-03-01', '2026-06-30',
        [
            ['2026-03', '2026-03-01', '150.00', '100.00', '50.00'],
            ['2026-04', '2026-04-01', '0.00', '0.00', '0.00'],
            ['2026-05', '2026-05-01', '200.00', '80.00', '120.00'],
            ['2026-06', '2026-06-01', '0.00', '0.00', '0.00'],
        ],
        ['350.00', '180.00', '170.00'],
    ],
    'year' => [
        SalesGranularity::Year, '2026-01-01', '2027-12-31',
        [
            ['2026', '2026-01-01', '350.00', '180.00', '170.00'],
            ['2027', '2027-01-01', '1000.00', '0.00', '1000.00'],
        ],
        ['1350.00', '180.00', '1170.00'],
    ],
]);

// T-17
it('counts only the orders inside the range in the partial buckets at either end', function (SalesGranularity $granularity, string $from, string $to, array $orders, array $expected) {
    $customer = Customer::factory()->create();

    foreach ($orders as [$createdAt, $total]) {
        Report::order($customer, $createdAt, $total);
    }

    $series = Report::series($customer, $granularity, $from, $to);

    expect(array_column($series['points'], 'spent', 'bucket'))->toBe($expected);
})->with([
    'a month range that starts and ends mid-month' => [
        SalesGranularity::Month, '2026-03-20', '2026-05-10',
        [['2026-03-19 23:59:59', '1.00'], ['2026-03-20 00:00:00', '2.00'], ['2026-04-30 12:00:00', '4.00'], ['2026-05-10 23:59:59', '8.00'], ['2026-05-11 00:00:00', '16.00']],
        ['2026-03' => '2.00', '2026-04' => '4.00', '2026-05' => '8.00'],
    ],
    'a year range that starts and ends mid-year' => [
        SalesGranularity::Year, '2026-06-15', '2027-02-10',
        [['2026-06-14 23:59:59', '1.00'], ['2026-06-15 00:00:00', '2.00'], ['2027-02-10 23:59:59', '4.00'], ['2027-02-11 00:00:00', '8.00']],
        ['2026' => '2.00', '2027' => '4.00'],
    ],
]);

// T-22
it('gives a total collected that equals the dashboard Real income for the same orders and range', function () {
    $mix = Report::mix();
    $second = Customer::factory()->create();
    Report::order($second, '2026-05-12 10:00:00', '300.00', OrderStatus::Delivered, PaymentStatus::PartiallyRefunded, '100.00');
    Report::order($second, '2026-05-13 10:00:00', '1000.00', OrderStatus::Delivered, PaymentStatus::Refunded, '950.00', '50.00');
    Report::order($second, '2026-05-14 10:00:00', '70.00', OrderStatus::Cancelled, PaymentStatus::Paid, '0.00', '70.00');

    $dashboard = app(GetSalesSeries::class)(SalesGranularity::Day, Report::day('2026-05-01'), Report::day('2026-05-31'));

    $reported = bcadd(
        Report::summary($mix['customer'], '2026-05-01', '2026-05-31')['totalCollected'],
        bcadd(
            Report::summary($second, '2026-05-01', '2026-05-31')['totalCollected'],
            Report::summary($mix['other'], '2026-05-01', '2026-05-31')['totalCollected'],
            2,
        ),
        2,
    );

    // The deleted customer's order is the one dashboard figure no report reaches, and it collected nothing.
    expect($reported)->toBe($dashboard['totalIncome']);
});

// T-23
it('returns an all-zero series for a customer with no orders, without an exception', function (SalesGranularity $granularity) {
    $customer = Customer::factory()->create();

    $series = Report::series($customer, $granularity, '2026-05-01', '2026-05-03');

    expect($series['totalSpent'])->toBe('0.00')
        ->and($series['totalCollected'])->toBe('0.00')
        ->and($series['totalDebt'])->toBe('0.00')
        ->and($series['points'])->not->toBeEmpty()
        ->and(array_unique(array_merge(...array_map(fn (array $point): array => [$point['spent'], $point['collected'], $point['debt']], $series['points']))))->toBe(['0.00']);
})->with([SalesGranularity::Day, SalesGranularity::Month, SalesGranularity::Year]);

// T-10
it('returns only the contract keys and types, never a model', function () {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 10:00:00', '100.00');

    $series = Report::series($customer, SalesGranularity::Day, '2026-05-01', '2026-05-31');

    expect(array_keys($series))->toBe(['granularity', 'from', 'to', 'totalSpent', 'totalCollected', 'totalDebt', 'points'])
        ->and($series['granularity'])->toBe(SalesGranularity::Day)
        ->and($series['from'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($series['to'])->toBeInstanceOf(CarbonImmutable::class)
        ->and([$series['totalSpent'], $series['totalCollected'], $series['totalDebt']])->each->toBeString()
        ->and($series['points'])->toHaveCount(31);

    foreach ($series['points'] as $point) {
        expect(array_keys($point))->toBe(['bucket', 'label', 'spent', 'collected', 'debt'])
            ->and($point['label'])->toBeInstanceOf(CarbonImmutable::class)
            ->and([$point['bucket'], $point['spent'], $point['collected'], $point['debt']])->each->toBeString();
    }
});
