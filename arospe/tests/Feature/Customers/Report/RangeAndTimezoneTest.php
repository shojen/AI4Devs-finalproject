<?php

// Story 0111 (T-8, T-11, T-12, T-12b, T-27, T-29; FD-7, FD-11) -- the range of both report actions: the default
// "last 30 days ending today", the half-open day rule in the Europe/Madrid app timezone, validation with the
// dashboard's messages, the one-bound refusal, hostile arguments and the extremes of the calendar.
// Phase 3 TDD red step: the actions do not exist yet.

use App\Actions\Customers\GetCustomerReportSeries;
use App\Actions\Customers\GetCustomerReportSummary;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Dashboard\DomainQueryLog;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
});

// T-8
it('defaults to the last 30 days ending today in the app timezone, Day buckets whatever the granularity', function (string $now, string $first, string $last) {
    $this->travelTo(CarbonImmutable::parse($now));
    $customer = Customer::factory()->create();

    $series = Report::series($customer);

    expect($series['granularity'])->toBe(SalesGranularity::Day)
        ->and($series['points'])->toHaveCount(30)
        ->and($series['points'][0]['bucket'])->toBe($first)
        ->and($series['points'][29]['bucket'])->toBe($last)
        ->and($series['from']->format('Y-m-d H:i:s'))->toBe("{$first} 00:00:00")
        ->and($series['to']->format('Y-m-d H:i:s'))->toBe("{$last} 00:00:00");

    foreach (SalesGranularity::cases() as $granularity) {
        $summary = Report::summary($customer, null, null, $granularity);

        expect($summary['from']->format('Y-m-d'))->toBe($first)
            ->and($summary['to']->format('Y-m-d'))->toBe($last);
    }
})->with([
    'noon in Madrid' => ['2026-11-15 12:00:00 Europe/Madrid', '2026-10-17', '2026-11-15'],
    '23:30 UTC is already the next Madrid day' => ['2026-11-15 23:30:00 UTC', '2026-10-18', '2026-11-16'],
    'across the autumn DST change' => ['2026-10-26 09:00:00 Europe/Madrid', '2026-09-27', '2026-10-26'],
]);

it('keeps the default 30-day range for Month and Year series, as the same 30 days', function (SalesGranularity $granularity, int $buckets) {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00 Europe/Madrid'));

    $series = Report::series(Customer::factory()->create(), $granularity);

    expect($series['points'])->toHaveCount($buckets)
        ->and($series['from']->format('Y-m-d'))->toBe('2026-10-17')
        ->and($series['to']->format('Y-m-d'))->toBe('2026-11-15');
})->with([
    'month' => [SalesGranularity::Month, 2],
    'year' => [SalesGranularity::Year, 1],
]);

// T-11, T-12b
it('applies the half-open day rule: the start is included, the previous second excluded, the last day whole, the next midnight excluded', function (string $day, string $dayBefore, string $dayAfter) {
    $customer = Customer::factory()->create();
    Report::order($customer, "{$dayBefore} 23:59:59", '1.00');
    Report::order($customer, "{$day} 00:00:00", '2.00');
    Report::order($customer, "{$day} 12:00:00", '4.00');
    Report::order($customer, "{$day} 23:59:59", '8.00');
    Report::order($customer, "{$dayAfter} 00:00:00", '16.00');

    $summary = Report::summary($customer, $day, $day);
    $series = Report::series($customer, SalesGranularity::Day, $day, $day);

    expect($summary['totalSpent'])->toBe('14.00')
        ->and($summary['orderCount'])->toBe(3)
        ->and($series['totalSpent'])->toBe('14.00')
        ->and($series['points'])->toHaveCount(1)
        ->and($summary['from']->format('Y-m-d H:i:s'))->toBe("{$day} 00:00:00")
        ->and($summary['to']->format('Y-m-d H:i:s'))->toBe("{$day} 00:00:00")
        ->and($series['from']->format('Y-m-d'))->toBe($day)
        ->and($series['to']->format('Y-m-d'))->toBe($day);
})->with([
    'an ordinary day' => ['2026-05-10', '2026-05-09', '2026-05-11'],
    'the spring-forward day' => ['2026-03-29', '2026-03-28', '2026-03-30'],
    'the fall-back day' => ['2026-10-25', '2026-10-24', '2026-10-26'],
    'a leap day' => ['2028-02-29', '2028-02-28', '2028-03-01'],
]);

it('reads each bound as its own app-timezone day, whatever time of day or zone it carries', function () {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-05-10 00:30:00', '2.00');
    Report::order($customer, '2026-05-11 23:30:00', '4.00');
    Report::order($customer, '2026-05-09 23:30:00', '1.00');
    Report::order($customer, '2026-05-12 00:30:00', '8.00');

    // 2026-05-09 23:00 UTC is 2026-05-10 01:00 in Madrid; 2026-05-11 21:30 UTC is 2026-05-11 23:30 in Madrid.
    $summary = app(GetCustomerReportSummary::class)(
        $customer,
        CarbonImmutable::parse('2026-05-09 23:00:00', 'UTC'),
        CarbonImmutable::parse('2026-05-11 21:30:00', 'UTC'),
    );

    expect($summary['totalSpent'])->toBe('6.00')
        ->and($summary['from']->format('Y-m-d'))->toBe('2026-05-10')
        ->and($summary['to']->format('Y-m-d'))->toBe('2026-05-11');
});

it('reports orderCount over every counted order, not the length of the list', function () {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, 205, '1.00', '2026-05-30 12:00:00', 60);

    $summary = Report::summary($customer, '2026-05-01', '2026-05-31');

    expect($summary['orderCount'])->toBe(205)
        ->and(count($summary['orders']))->toBeLessThan($summary['orderCount']);
});

// T-12
it('refuses an invalid range with the dashboard message before reading any order, in both actions', function (
    string $action,
    SalesGranularity $granularity,
    string $from,
    string $to,
    string $messageKey,
    array $replace,
) {
    $customer = Customer::factory()->create();
    $thrown = null;

    $queries = DomainQueryLog::capture(function () use ($action, $customer, $from, $to, $granularity, &$thrown): void {
        try {
            Report::run($action, $customer, $from, $to, $granularity);
        } catch (ValidationException $exception) {
            $thrown = $exception;
        }
    }, ['orders']);

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and(array_keys($thrown->errors()))->toBe(['range'])
        ->and($thrown->errors()['range'])->toBe([__($messageKey, $replace)])
        ->and($queries['orders'])->toBe(0);
})->with(function () {
    $cases = [
        'inverted range' => [SalesGranularity::Day, '2026-05-05', '2026-05-01', 'dashboard.errors.range_invalid', []],
        'first year 999' => [SalesGranularity::Day, '0999-12-31', '1000-01-01', 'dashboard.errors.range_invalid', []],
        'last year 9999' => [SalesGranularity::Day, '9998-12-31', '9999-01-01', 'dashboard.errors.range_invalid', []],
        '367 day buckets' => [SalesGranularity::Day, '2028-01-01', '2029-01-01', 'dashboard.errors.range_too_long', ['max' => 366]],
        '121 month buckets' => [SalesGranularity::Month, '2020-01-01', '2030-01-01', 'dashboard.errors.range_too_long', ['max' => 120]],
        '51 year buckets' => [SalesGranularity::Year, '1990-01-01', '2040-12-31', 'dashboard.errors.range_too_long', ['max' => 50]],
    ];

    foreach ($cases as $name => $case) {
        foreach (['summary', 'series'] as $action) {
            yield "{$name}, {$action}" => [$action, ...$case];
        }
    }
});

it('accepts the ranges just inside the limits, in both actions', function (string $action, SalesGranularity $granularity, string $from, string $to, int $buckets) {
    $customer = Customer::factory()->create();

    $result = Report::run($action, $customer, $from, $to, $granularity);

    expect($result)->toBeArray();

    if ($action === 'series') {
        expect($result['points'])->toHaveCount($buckets);
    }
})->with(function () {
    $cases = [
        'a single day' => [SalesGranularity::Day, '2026-05-10', '2026-05-10', 1],
        '366 day buckets' => [SalesGranularity::Day, '2028-01-01', '2028-12-31', 366],
        '10 years of months' => [SalesGranularity::Month, '2020-01-01', '2029-12-31', 120],
        '50 years' => [SalesGranularity::Year, '1990-01-01', '2039-12-31', 50],
        'the first supported year' => [SalesGranularity::Day, '1000-01-01', '1000-01-02', 2],
        'the last supported year' => [SalesGranularity::Day, '9998-12-30', '9998-12-31', 2],
    ];

    foreach ($cases as $name => $case) {
        foreach (['summary', 'series'] as $action) {
            yield "{$name}, {$action}" => [$action, ...$case];
        }
    }
});

it('refuses exactly one bound with the range_both_bounds message on the range key, before any order query', function (string $action, ?string $from, ?string $to) {
    $customer = Customer::factory()->create();
    $thrown = null;

    $queries = DomainQueryLog::capture(function () use ($action, $customer, $from, $to, &$thrown): void {
        try {
            Report::run($action, $customer, $from, $to);
        } catch (ValidationException $exception) {
            $thrown = $exception;
        }
    }, ['orders']);

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and(array_keys($thrown->errors()))->toBe(['range'])
        ->and($thrown->errors()['range'])->toBe([__('customers.report.errors.range_both_bounds')])
        ->and($thrown->errors()['range'][0])->not->toBe('customers.report.errors.range_both_bounds')
        ->and($queries['orders'])->toBe(0);
})->with(function () {
    foreach (['summary', 'series'] as $action) {
        yield "only from, {$action}" => [$action, '2026-05-01', null];
        yield "only to, {$action}" => [$action, null, '2026-05-31'];
    }
});

it('translates the one-bound refusal in both admin locales', function (string $locale) {
    expect(trans('customers.report.errors.range_both_bounds', [], $locale))->not->toBe('customers.report.errors.range_both_bounds');
})->with(['en', 'es']);

// T-27
it('refuses hostile arguments with a typed error, never a SQL error or an unbounded query', function (string $action, array $arguments) {
    $customer = Customer::factory()->create();
    $class = $action === 'summary' ? GetCustomerReportSummary::class : GetCustomerReportSeries::class;

    $queries = DomainQueryLog::capture(function () use ($class, $customer, $arguments): void {
        expect(fn () => app($class)($customer, ...$arguments))->toThrow(TypeError::class);
    }, ['orders']);

    expect($queries['orders'])->toBe(0);
})->with(function () {
    $summaryCases = [
        'a malformed from date' => [['2026-13-45', CarbonImmutable::parse('2026-05-01')]],
        'a from of the wrong type' => [[['2026-05-01'], CarbonImmutable::parse('2026-05-01')]],
        'an unknown granularity' => [[null, null, 'hour']],
        'a granularity from an array' => [[null, null, ['day']]],
    ];

    foreach ($summaryCases as $name => $case) {
        yield "{$name}, summary" => ['summary', $case[0]];
    }

    $seriesCases = [
        'an unknown granularity' => ['hour'],
        'a null granularity' => [null],
        'a malformed from date' => [SalesGranularity::Day, '2026-13-45', CarbonImmutable::parse('2026-05-01')],
        'a to of the wrong type' => [SalesGranularity::Day, CarbonImmutable::parse('2026-05-01'), 20260501],
    ];

    foreach ($seriesCases as $name => $case) {
        yield "{$name}, series" => ['series', $case];
    }
});

it('refuses a model of another type in place of the customer, in both actions', function (string $class) {
    expect(fn () => app($class)(Order::factory()->create(), null, null))->toThrow(TypeError::class);
})->with([GetCustomerReportSummary::class, GetCustomerReportSeries::class]);

// T-29
it('reads the extremes of the calendar without an exception', function (SalesGranularity $granularity, string $from, string $to, string $createdAt, string $expectedSpent) {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, 1, '7.00', $createdAt);

    $summary = Report::summary($customer, $from, $to, $granularity);
    $series = Report::series($customer, $granularity, $from, $to);

    expect($summary['totalSpent'])->toBe($expectedSpent)
        ->and($series['totalSpent'])->toBe($expectedSpent);
})->with([
    'the start of the TIMESTAMP range' => [SalesGranularity::Year, '1970-01-01', '1970-12-31', '1970-01-02 12:00:00', '7.00'],
    'the end of the TIMESTAMP range' => [SalesGranularity::Year, '2038-01-01', '2038-12-31', '2038-01-18 12:00:00', '7.00'],
    'year 1000 has no orders' => [SalesGranularity::Day, '1000-01-01', '1000-01-02', '2026-05-10 12:00:00', '0.00'],
    'year 9998 has no orders' => [SalesGranularity::Day, '9998-12-30', '9998-12-31', '2026-05-10 12:00:00', '0.00'],
]);
