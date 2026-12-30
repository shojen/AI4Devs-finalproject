<?php

// Story 0112 -- the customer report screen: figures, period state, refusals and empty states
// (T-1..T-8, T-12..T-14, T-17, T-19). Time is frozen at 2026-11-15, Europe/Madrid.

use App\Actions\Customers\GetCustomerReportSeries;
use App\Actions\Customers\GetCustomerReportSummary;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Customers\Report as ReportScreen;
use App\Models\Customer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Customers\CustomerReportUi as Ui;
use Tests\Support\Dashboard\DashboardUi as Dom;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
    Ui::today();
});

/**
 * Wrap both report actions so every range they receive is recorded.
 *
 * @param  list<array{0: bool, 1: bool}>  $calls  [has a start, has an end] per call
 */
function recordReportRanges(array &$calls): void
{
    $summary = app(GetCustomerReportSummary::class);
    $series = app(GetCustomerReportSeries::class);

    test()->mock(GetCustomerReportSummary::class)->shouldReceive('__invoke')->andReturnUsing(function ($customer, $from = null, $to = null, ...$rest) use (&$calls, $summary) {
        $calls[] = [$from !== null, $to !== null];

        return $summary($customer, $from, $to, ...$rest);
    });
    test()->mock(GetCustomerReportSeries::class)->shouldReceive('__invoke')->andReturnUsing(function ($customer, $granularity, $from = null, $to = null) use (&$calls, $series) {
        $calls[] = [$from !== null, $to !== null];

        return $series($customer, $granularity, $from, $to);
    });
}

// T-1
it('shows the figures of the last 30 days in the tiles, and everything owed whatever its date', function () {
    ['customer' => $customer] = Ui::fixture();

    $tiles = Ui::tiles(Ui::component($customer)->html());

    expect($tiles['orders'])->toBe('3')
        ->and($tiles['spent'])->toBe('€ 360.00')
        ->and($tiles['collected'])->toBe('Collected: € 150.00')
        ->and($tiles['average'])->toBe('€ 120.00')
        ->and($tiles['debt'])->toBe('€ 250.00')
        ->and($tiles['debt-range'])->toBe('Debt in this period: € 210.00');
});

it('marks a debt with the word owed, and does not when nothing is owed', function () {
    ['customer' => $debtor] = Ui::fixture();
    $settled = Customer::factory()->create();
    Report::order($settled, '2026-11-10 10:00:00', '10.00', OrderStatus::Delivered, PaymentStatus::Paid);

    expect(Dom::text(Ui::component($debtor)->html(), 'report-kpi-owed'))->toBe('owed')
        ->and(Dom::present(Ui::component($settled)->html(), 'report-kpi-owed'))->toBeFalse();
});

// T-2
it('prints exact cents', function () {
    $customer = Customer::factory()->create();

    foreach (['2026-11-10', '2026-11-11', '2026-11-12'] as $day) {
        Report::order($customer, $day.' 10:00:00', '33.33');
    }

    $html = Ui::component($customer)->html();
    preg_match('/<table.*<\/table>/s', $html, $tables);

    expect(Ui::tiles($html)['spent'])->toBe('€ 99.99')
        ->and(implode(' ', Ui::tiles($html)))->not->toMatch('/\d+\.\d{3,}|\dE[+-]?\d/')
        ->and(strip_tags($tables[0]))->not->toMatch('/\d+\.\d{3,}/');
});

// T-3
it('covers today and the 29 days before it by default, on Madrid days', function () {
    $customer = Customer::factory()->create();
    $first = Report::order($customer, '2026-10-17 00:00:00');
    $last = Report::order($customer, '2026-11-15 23:59:59');
    Report::order($customer, '2026-10-16 23:59:59');
    Report::order($customer, '2026-11-16 00:00:00');

    $html = Ui::component($customer)->html();

    expect(Dom::text($html, 'report-subtitle'))->toBe('From October 17, 2026 to November 15, 2026')
        ->and(Ui::orderIds($html))->toBe([$last->id, $first->id]);
});

it('uses the Madrid date just after midnight, when UTC is still on the previous day', function () {
    $this->travelTo(Report::day('2026-11-15 00:30:00'));

    $html = Ui::component(Ui::fixture()['customer'])->html();

    expect(Dom::text($html, 'report-subtitle'))->toContain('November 15, 2026');
});

// T-4
it('applies a preset', function (string $preset, string $from, string $to, string $granularity, string $subtitle) {
    $component = Ui::component(Ui::fixture()['customer'], ['g' => 'month'])
        ->call('applyPreset', $preset)
        ->assertSet('from', $from)
        ->assertSet('to', $to)
        ->assertSet('draftFrom', $from)
        ->assertSet('draftTo', $to)
        ->assertSet('granularity', $granularity);

    $html = $component->html();
    $pressed = array_values(array_filter(
        Dom::hooksStartingWith($html, 'report-preset-'),
        fn (string $hook): bool => Dom::attribute($html, $hook, 'aria-pressed') === 'true',
    ));

    expect($pressed)->toBe(['report-preset-'.$preset])
        ->and(Dom::text($html, 'report-subtitle'))->toBe($subtitle);
})->with([
    ['last_7_days', '2026-11-09', '2026-11-15', 'day', 'From November 9, 2026 to November 15, 2026'],
    ['last_30_days', '', '', 'day', 'From October 17, 2026 to November 15, 2026'],
    ['this_month', '2026-11-01', '2026-11-15', 'day', 'From November 1, 2026 to November 15, 2026'],
    ['this_year', '2026-01-01', '2026-11-15', 'month', 'From January 1, 2026 to November 15, 2026'],
]);

it('ignores an unknown preset', function () {
    Ui::component(Ui::fixture()['customer'], ['from' => '2026-10-01', 'to' => '2026-10-31'])
        ->call('applyPreset', 'last_century')
        ->assertSet('from', '2026-10-01')
        ->assertSet('to', '2026-10-31')
        ->assertHasNoErrors();
});

// T-5
it('applies two dates together, and clearing both goes back to the last 30 days', function () {
    $component = Ui::component(Ui::fixture()['customer'])
        ->set('draftFrom', '2026-09-01')
        ->set('draftTo', '2026-09-30');

    expect(Ui::tiles($component->html())['spent'])->toBe('€ 360.00');

    $component->call('applyRange')->assertSet('from', '2026-09-01')->assertSet('to', '2026-09-30')->assertHasNoErrors();

    expect(Ui::tiles($component->html())['spent'])->toBe('€ 40.00');

    $component->set('draftFrom', '')->set('draftTo', '')->call('applyRange')->assertSet('from', '')->assertSet('to', '');

    expect(Ui::tiles($component->html())['spent'])->toBe('€ 360.00');
});

it('refuses a single date and keeps the report as it was', function (string $draft) {
    $component = Ui::component(Ui::fixture()['customer'], ['from' => '2026-09-01', 'to' => '2026-09-30'])
        ->set('draftFrom', '')
        ->set('draftTo', '')
        ->set($draft, '2026-10-01')
        ->call('applyRange')
        ->assertHasErrors('range')
        ->assertSet('from', '2026-09-01')
        ->assertSet('to', '2026-09-30');

    expect(Dom::text($component->html(), 'report-range-error'))->toBe(__('customers.report.errors.range_both_bounds'))
        ->and(Ui::tiles($component->html())['spent'])->toBe('€ 40.00');
})->with(['draftFrom', 'draftTo']);

// T-6
it('refuses a range the backend refuses, keeping the figures and the chart', function (string $from, string $to, string $key, array $replace) {
    $component = Ui::component(Ui::fixture()['customer']);
    $before = Ui::tiles($component->html());

    $component->set('draftFrom', $from)->set('draftTo', $to)->call('applyRange')
        ->assertHasErrors('range')
        ->assertSet('from', '')
        ->assertSet('to', '');

    $html = $component->html();

    expect(Dom::text($html, 'report-range-error'))->toBe(__($key, $replace))
        ->and(Ui::tiles($html))->toBe($before);

    // The next accepted change clears the message.
    $component->call('applyPreset', 'last_7_days')->assertHasNoErrors();
})->with([
    'inverted' => ['2026-10-31', '2026-10-01', 'dashboard.errors.range_invalid', []],
    'over the day cap' => ['2020-01-01', '2026-10-01', 'dashboard.errors.range_too_long', ['max' => 366]],
    'year out of window' => ['0026-10-01', '0026-10-31', 'dashboard.errors.range_invalid', []],
    'not a date' => ['2026-02-31', '2026-03-31', 'dashboard.sales.date_invalid', []],
]);

it('restores a refused write to a URL property', function (string $property, string $value) {
    $component = Ui::component(Ui::fixture()['customer'], ['g' => 'month', 'from' => '2020-01-01', 'to' => '2026-11-15']);
    $before = [$component->get('granularity'), $component->get('from'), $component->get('to')];
    $tiles = Ui::tiles($component->html());

    $component->set($property, $value)->assertHasErrors('range');

    expect([$component->get('granularity'), $component->get('from'), $component->get('to')])->toBe($before)
        ->and(Ui::tiles($component->html()))->toBe($tiles);
})->with([
    'day buckets over the cap' => ['granularity', 'day'],
    'inverted' => ['from', '2026-12-01'],
    'one bound only' => ['to', ''],
    'garbage date' => ['from', 'yesterday'],
]);

it('survives a hand-made request that writes both dates at once, and keeps the previous period', function (array $query, array $updates) {
    $component = Ui::component(Ui::fixture()['customer'], $query);
    $before = [$component->get('from'), $component->get('to')];

    $component->update(updates: $updates)->assertOk()->assertHasErrors('range');

    expect([$component->get('from'), $component->get('to')])->toBe($before);
})->with([
    'from the default' => [[], ['from' => '2026-10-01', 'to' => '2026-10-31']],
    'clearing a period' => [['from' => '2026-10-01', 'to' => '2026-10-31'], ['from' => '', 'to' => '']],
]);

it('refuses an unknown grouping', function () {
    Ui::component(Ui::fixture()['customer'])->set('granularity', 'week')->assertHasErrors('granularity')->assertSet('granularity', 'day');
});

it('keeps the period when the grouping changes', function () {
    $component = Ui::component(Ui::fixture()['customer'], ['from' => '2026-09-01', 'to' => '2026-10-31'])
        ->set('granularity', 'month')
        ->assertSet('from', '2026-09-01')
        ->assertSet('to', '2026-10-31');

    expect($component->html())->toContain('wire:key="chart-month2026-09-012026-10-31"');
});

// T-7
it('opens the default report from a broken link', function (array $query) {
    Ui::component(Ui::fixture()['customer'], $query)
        ->assertSet('from', '')
        ->assertSet('to', '')
        ->assertSet('granularity', 'day')
        ->assertHasNoErrors()
        ->assertOk();
})->with([
    'garbage' => [['from' => 'garbage', 'to' => '2026-10-31']],
    'one bound' => [['from' => '2026-10-01']],
    'unknown grouping' => [['g' => 'week']],
    'impossible day' => [['from' => '2026-02-01', 'to' => '2026-02-31']],
    'inverted' => [['from' => '2026-10-31', 'to' => '2026-10-01']],
    'over the cap' => [['from' => '2000-01-01', 'to' => '2026-10-01']],
    'array bound' => [['from' => ['x'], 'to' => '2026-10-31']],
    'array grouping' => [['g' => ['month']]],
]);

it('restores a valid link', function () {
    $component = Ui::component(Ui::fixture()['customer'], ['from' => '2026-10-01', 'to' => '2026-10-31', 'g' => 'month'])
        ->assertSet('from', '2026-10-01')
        ->assertSet('draftFrom', '2026-10-01')
        ->assertSet('draftTo', '2026-10-31')
        ->assertSet('granularity', 'month');

    expect(array_keys(Ui::chartRows($component->html())))->toBe(['2026-10']);
});

it('publishes the period and the grouping to the address', function () {
    $url = Ui::component(Ui::fixture()['customer'])->effects['url'] ?? [];

    expect(array_map(fn (array $entry): string => $entry['as'], $url))->toEqualCanonicalizing(['from' => 'from', 'to' => 'to', 'granularity' => 'g']);
});

// T-8
it('never asks the backend for a period with a single date', function () {
    ['customer' => $customer] = Ui::fixture();
    $calls = [];
    recordReportRanges($calls);

    Ui::component($customer, ['from' => '2026-10-01']);
    Ui::component($customer, ['to' => '2026-10-01']);
    Ui::component($customer)->set('draftFrom', '2026-10-01')->call('applyRange')->set('from', '2026-10-01')->set('to', '2026-10-31');

    expect($calls)->not->toBeEmpty();

    foreach ($calls as [$hasFrom, $hasTo]) {
        expect($hasFrom)->toBe($hasTo);
    }
});

// T-12
it('shows zeros, no average and what is still owed for a period without orders', function () {
    ['customer' => $customer] = Ui::fixture();

    $html = Ui::component($customer, ['from' => '2026-08-01', 'to' => '2026-08-31'])->html();
    $tiles = Ui::tiles($html);

    expect($tiles['orders'])->toBe('0')
        ->and($tiles['spent'])->toBe('€ 0.00')
        ->and($tiles['average'])->toBe('—')
        ->and($tiles['debt'])->toBe('€ 250.00')
        ->and($tiles['debt-range'])->toBe('Debt in this period: € 0.00')
        ->and($html)->toContain(e(__('customers.report.kpi.average_none')))
        ->and($html)->toContain(e(__('customers.report.kpi.definitions.owes_now')))
        ->and($html)->toContain(__('customers.report.table.empty'))
        ->and(Dom::text($html, 'report-chart-empty'))->toBe('No orders in this period')
        ->and(Dom::present($html, 'report-chart-canvas'))->toBeTrue()
        ->and(Dom::present($html, 'report-no-orders'))->toBeFalse();
});

it('does not call a period empty when its only order was fully refunded', function () {
    $customer = Customer::factory()->create();
    Report::order($customer, '2026-11-10 10:00:00', '50.00', OrderStatus::Delivered, PaymentStatus::Refunded, '50.00');

    $html = Ui::component($customer)->html();

    expect(Ui::tiles($html)['orders'])->toBe('1')
        ->and(Dom::present($html, 'report-chart-empty'))->toBeFalse();
});

// T-13
it('says a customer without any order has none, with a way back', function () {
    $customer = Customer::factory()->create();

    $html = Ui::component($customer)->assertOk()->html();

    expect(Dom::text($html, 'report-no-orders'))->toContain(__('customers.report.no_orders'))
        ->and($html)->toContain(route('customers.show', $customer));
});

it('does not say so for a customer whose only order is old or cancelled', function (string $date, OrderStatus $status) {
    $customer = Customer::factory()->create();
    Report::order($customer, $date, '10.00', $status, PaymentStatus::PendingPayment);

    expect(Dom::present(Ui::component($customer)->html(), 'report-no-orders'))->toBeFalse();
})->with([
    'old' => ['2025-01-01 10:00:00', OrderStatus::Delivered],
    'cancelled' => ['2026-11-10 10:00:00', OrderStatus::Cancelled],
]);

// T-14
it('lists the 200 newest of 205 orders, says so, and counts them all', function () {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, 205, '1.00', '2026-11-14 12:00:00', 60);

    $html = Ui::component($customer)->html();

    expect(Ui::orderIds($html))->toHaveCount(200)
        ->and(Dom::text($html, 'report-orders-truncated'))->toContain('200')->toContain('205')
        ->and(Ui::tiles($html)['orders'])->toBe('205')
        ->and(Ui::tiles($html)['spent'])->toBe('€ 205.00');
});

it('has no truncation note when every order is listed', function () {
    expect(Dom::present(Ui::component(Ui::fixture()['customer'])->html(), 'report-orders-truncated'))->toBeFalse();
});

// T-17
it('remounts the chart for a new period or grouping, and not for a refused one', function () {
    $key = function (string $html): string {
        preg_match('/wire:key="(chart-[^"]*)"/', $html, $matches);

        return $matches[1] ?? '';
    };
    $component = Ui::component(Ui::fixture()['customer']);
    $default = $key($component->html());

    $component->set('draftFrom', '2026-10-31')->set('draftTo', '2026-10-01')->call('applyRange');
    expect($default)->not->toBe('')->and($key($component->html()))->toBe($default);

    $preset = $key($component->call('applyPreset', 'this_month')->html());
    $month = $key($component->set('granularity', 'month')->html());

    expect(array_unique([$default, $preset, $month]))->toHaveCount(3);
});

// T-19
it('reads the orders table a fixed number of times, however many orders there are', function () {
    $count = function (int $orders): array {
        $customer = Customer::factory()->create();
        Report::insertOrders($customer, $orders, '1.00', '2026-11-14 12:00:00', 60);
        $statements = 0;
        $total = 0;
        $recording = true;
        DB::listen(function (QueryExecuted $query) use (&$statements, &$total, &$recording): void {
            $total += $recording ? 1 : 0;

            if ($recording && preg_match('/from `(orders|customers)`/', $query->sql) === 1) {
                $statements++;
            }
        });
        Ui::component($customer);
        $recording = false;

        return [$statements, $total];
    };

    // Screen: the customer, then the summary's three. Chart: the customer, then the series' two.
    // The first call only warms the permission cache.
    $count(1);
    $one = $count(1);

    expect($one[0])->toBe(7)->and($count(200))->toBe($one);
});

it('loads the chart lazily: the page carries its placeholder and no chart data', function () {
    $html = Livewire::test(ReportScreen::class, ['customer' => Ui::fixture()['customer']])->html();

    expect($html)->toContain('__lazyLoad')
        ->and($html)->toContain(__('customers.report.chart.loading'))
        ->and(Dom::present($html, 'report-chart-data'))->toBeFalse();
});
