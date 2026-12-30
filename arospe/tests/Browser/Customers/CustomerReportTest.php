<?php

// Story 0112 -- the customer report in a real browser (B-1..B-9).
//
// SELECTORS: data-test hooks only. The canvas is asserted through `canvas.chartInstance`, never pixels.
// WAITS: conditions polled inside the page (SalesChartBrowser::waitUntil), never networkidle or a sleep.
// Orders are seeded relative to today. Multi-step flows run in retry(3, ..., 250), each attempt on a fresh
// page, for the repo's documented reason: a click -> Livewire -> chart chain can pass Playwright's fixed 5 s
// ceiling on a loaded CI runner.

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Dashboard\SalesChartBrowser as Chart;

const REPORT_CANVAS = 'report-chart-canvas';
const REPORT_CREATIONS_JS = 'window.__customerReportChartCreations ?? 0';

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();

    $at = fn (int $daysAgo): string => Chart::today()->subDays($daysAgo)->setTime(12, 0)->format('Y-m-d H:i:s');

    $this->customer = Customer::factory()->create(['name' => 'Marta Vidal']);
    Report::order($this->customer, $at(3), '100.50', OrderStatus::Delivered, PaymentStatus::Paid);
    Report::order($this->customer, $at(2), '60.00');
    Report::order($this->customer, $at(1), '200.00', OrderStatus::Processing, PaymentStatus::PartiallyPaid, '0.00', '50.00');
    Report::order($this->customer, $at(20), '30.00');
});

function reportWaitForChart(mixed $page): void
{
    Chart::waitUntil($page, "document.querySelector('[data-test=\"".REPORT_CANVAS."\"]')?.dataset.chartReady === 'true'");
}

/** Waits until the live chart holds this many buckets. */
function reportWaitForBuckets(mixed $page, int $count): void
{
    Chart::waitUntil($page, Chart::chartJs(REPORT_CANVAS).".data.labels.length === {$count}");
}

/** Asserts the chart holds exactly the backend's series for the period. */
function reportExpectSeries(mixed $page, Customer $customer, SalesGranularity $granularity, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): void
{
    $points = Report::series($customer, $granularity, $from?->format('Y-m-d'), $to?->format('Y-m-d'))['points'];
    $snapshot = Chart::snapshot($page, REPORT_CANVAS);

    expect($snapshot['labels'])->toBe(array_map(fn (array $point): string => Chart::label($point['label'], $granularity->value), $points))
        ->and(array_column($snapshot['datasets'], 'label'))->toBe(['Spent', 'Collected', 'Debt']);

    foreach (['spent', 'collected', 'debt'] as $index => $key) {
        expect($snapshot['datasets'][$index]['data'])->toEqual(array_map(fn (array $point): float => (float) $point[$key], $points));
    }
}

// B-1
test('the report opens from the list and from the detail, with one chart per visit', function () {
    retry(3, function () {
        $page = visit('/customers')->assertNoJavaScriptErrors()->click('@report-customer-'.$this->customer->id);
        reportWaitForChart($page);
        $page->assertSee('Report: Marta Vidal')->assertScript(REPORT_CREATIONS_JS, 1);

        // Away and back: the first chart is destroyed, a second one is created.
        $page->click('@report-back');
        Chart::waitUntil($page, "document.querySelector('[data-test=\"customer-report-link\"]') !== null");
        $page->click('@customer-report-link');
        reportWaitForChart($page);

        $page->assertScript(REPORT_CREATIONS_JS, 2)
            ->assertScript("document.querySelectorAll('canvas').length", 1)
            ->assertNoJavaScriptErrors();
    }, 250);
});

/** JS expression: every drawn bar and point, idle or hovered, has its series' token colour (the elements, not the datasets). */
function reportIsPaintedJs(): string
{
    $chart = Chart::chartJs(REPORT_CANVAS);

    return "['spent', 'collected', 'debt'].every((token, index) => { const colour = getComputedStyle(document.documentElement).getPropertyValue('--chart-' + token).trim(); const meta = {$chart}.getDatasetMeta(index); return colour !== '' && meta.data.length > 0 && meta.data.every((e) => e.options.backgroundColor === colour) && meta.controller.getStyle(0, true).backgroundColor === colour; })";
}

// B-2
test('the chart holds the seeded figures of the last 30 days', function () {
    $page = visit(route('customers.report', $this->customer))->assertNoJavaScriptErrors();
    reportWaitForChart($page);

    reportExpectSeries($page, $this->customer, SalesGranularity::Day);

    $datasets = Chart::snapshot($page, REPORT_CANVAS)['datasets'];

    expect(array_slice($datasets[0]['data'], -4))->toEqual([100.5, 60, 200, 0])
        ->and(array_slice($datasets[1]['data'], -4))->toEqual([100.5, 0, 50, 0])
        ->and(array_slice($datasets[2]['data'], -4))->toEqual([0, 60, 150, 0]);

    $page->assertScript(REPORT_CREATIONS_JS, 1)
        ->assertScript(reportIsPaintedJs(), true)
        ->assertScript(Chart::chartJs(REPORT_CANVAS).'.legend.legendItems.map((item) => item.text).join()', 'Spent,Collected,Debt')
        ->assertNoJavaScriptErrors();
});

// B-3
test('a preset redraws the chart, and the address keeps the period and grouping over a reload', function () {
    $today = Chart::today();

    retry(3, function () use ($today) {
        $page = visit(route('customers.report', $this->customer));
        reportWaitForChart($page);

        $page->click('@report-preset-last_7_days');
        reportWaitForBuckets($page, 7);
        reportExpectSeries($page, $this->customer, SalesGranularity::Day, $today->subDays(6), $today);
        $page->assertScript(REPORT_CREATIONS_JS, 2)->assertSeeIn('@report-kpi-spent', '360.50');

        // Day is the default grouping, so the address leaves it out.
        Chart::waitUntil($page, "new URLSearchParams(location.search).has('from')");
        $page->assertScript("new URLSearchParams(location.search).has('g')", false);

        $page->script("document.querySelector('[data-test=\"report-granularity\"] [value=\"year\"]').click()");
        Chart::waitUntil($page, Chart::chartJs(REPORT_CANVAS).'.data.labels[0].length === 4');
        Chart::waitUntil($page, "new URLSearchParams(location.search).get('g') === 'year'");

        $page->assertScript("new URLSearchParams(location.search).get('from')", $today->subDays(6)->format('Y-m-d'))
            ->assertScript("new URLSearchParams(location.search).get('to')", $today->format('Y-m-d'));

        $page->refresh();
        reportWaitForChart($page);
        reportExpectSeries($page, $this->customer, SalesGranularity::Year, $today->subDays(6), $today);
        $page->assertSeeIn('@report-kpi-spent', '360.50')->assertNoJavaScriptErrors();
    }, 250);
});

// B-4
test('a single date is refused without touching the report, and both dates redraw it', function () {
    $today = Chart::today();

    retry(3, function () use ($today) {
        $page = visit(route('customers.report', $this->customer));
        reportWaitForChart($page);

        $page->fill('@report-range-from', $today->subDays(4)->format('Y-m-d'))->click('@report-range-apply');
        Chart::waitUntil($page, "document.querySelector('[data-test=\"report-range-error\"]')?.textContent.includes('both')");
        $page->assertScript(Chart::chartJs(REPORT_CANVAS).'.data.labels.length', 30)
            ->assertScript(REPORT_CREATIONS_JS, 1)
            ->assertSeeIn('@report-kpi-spent', '390.50');

        $page->fill('@report-range-to', $today->subDays(2)->format('Y-m-d'))->click('@report-range-apply');
        reportWaitForBuckets($page, 3);
        reportExpectSeries($page, $this->customer, SalesGranularity::Day, $today->subDays(4), $today->subDays(2));
        $page->assertScript(REPORT_CREATIONS_JS, 2)->assertNoJavaScriptErrors();
    }, 250);
});

// B-5
test('a period without orders hides the canvas and still shows what is owed', function () {
    $page = visit(route('customers.report', [$this->customer, 'from' => '2020-01-01', 'to' => '2020-01-31']));
    reportWaitForChart($page);

    $page->assertVisible('@report-chart-empty')
        ->assertScript("document.querySelector('[data-test=\"report-chart-canvas\"]').offsetParent === null", true)
        ->assertSeeIn('@report-kpi-debt', '240.00')
        ->assertNoJavaScriptErrors();
});

// B-6
test('the theme recolours the same chart, both ways', function () {
    retry(3, function () {
        $page = visit(route('customers.report', $this->customer));
        reportWaitForChart($page);

        $chart = Chart::chartJs(REPORT_CANVAS);
        $colours = "() => JSON.stringify([...{$chart}.data.datasets.map((d) => d.backgroundColor), {$chart}.options.scales.x.ticks.color])";
        $read = fn (): array => json_decode((string) $page->script($colours), true, 512, JSON_THROW_ON_ERROR);

        $page->script("document.documentElement.classList.remove('dark')");
        Chart::waitUntil($page, reportIsPaintedJs());
        $light = $read();
        $page->script("() => { window.__remembered = {$chart}; return true; }");

        $page->script("document.documentElement.classList.add('dark')");
        Chart::waitUntil($page, reportIsPaintedJs());
        $dark = $read();

        foreach ($light as $index => $colour) {
            expect($colour)->not->toBe('')->and($dark[$index])->not->toBe($colour);
        }

        $page->script("document.documentElement.classList.remove('dark')");
        Chart::waitUntil($page, reportIsPaintedJs());

        expect($read())->toBe($light);
        $page->assertScript("window.__remembered === {$chart}", true)
            ->assertScript(REPORT_CREATIONS_JS, 1)
            ->assertNoJavaScriptErrors();
    }, 250);
});

// B-7
test('the chart data opens with the keyboard and the tile definitions take focus', function () {
    $page = visit(route('customers.report', $this->customer));
    reportWaitForChart($page);

    $page->assertScript("document.querySelector('[data-test=\"report-chart-data\"]').open", false)
        ->keys('[data-test="report-chart-data"] > summary', 'Enter')
        ->assertScript("document.querySelector('[data-test=\"report-chart-data\"]').open", true)
        ->assertScript("document.querySelectorAll('[data-test^=\"report-chart-row-\"]').length", 30);

    // Tab only once the focused button's tooltip is open and its next task has run. Flux registers the tooltip's
    // focus handling in a setTimeout; a Tab inside that gap, which only a script can hit, gets the focus handed back.
    $page->script("() => { document.querySelector('[data-test=\"report-definition-orders\"]').focus(); return true; }");
    Chart::waitUntil($page, "document.querySelector('[data-test=\"report-definition-orders\"]').parentElement.querySelector('[popover]').matches(':popover-open') && await new Promise((resolve) => setTimeout(() => resolve(true), 50))");

    $page->keys('@report-definition-orders', 'Tab')
        ->assertScript("document.activeElement.dataset.test === 'report-definition-spent'", true)
        ->assertNoJavaScriptErrors();
});

// B-8
test('on a phone the tiles stack and only the orders table scrolls sideways', function () {
    $page = visit(route('customers.report', $this->customer))->resize(375, 812);
    $page->script("document.querySelector('[data-test=\"report-orders-table\"]').scrollIntoView()");
    reportWaitForChart($page);

    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertScript("getComputedStyle(document.querySelector('[data-test=\"report-tiles\"]')).gridTemplateColumns.split(' ').length", 1)
        ->assertScript("(() => { const box = document.querySelector('[data-test=\"report-orders-table\"]'); return [box, ...box.querySelectorAll('*')].some((e) => e.scrollWidth > e.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(e).overflowX)); })()", true)
        ->assertScript("(() => { const r = document.querySelector('[data-test=\"report-chart-canvas\"]').getBoundingClientRect(); return r.width > 250 && r.right <= window.innerWidth; })()", true)
        ->assertNoJavaScriptErrors();
});

// B-9, isolated: a tooltip depends on synthetic pointer events and Chart.js's own hit-testing.
test('hovering a day shows its three figures with two decimals', function () {
    $label = Chart::label(Chart::today()->subDay(), 'day');

    retry(3, function () use ($label) {
        $page = visit(route('customers.report', $this->customer));
        reportWaitForChart($page);
        $chart = Chart::chartJs(REPORT_CANVAS);

        $page->script("() => { const c = {$chart}; c.canvas.scrollIntoView({ block: 'center' }); const p = c.getDatasetMeta(2).data[c.data.labels.indexOf(".json_encode($label).")]; const r = c.canvas.getBoundingClientRect(); c.canvas.dispatchEvent(new MouseEvent('mousemove', { bubbles: true, clientX: r.left + p.x, clientY: r.top + p.y })); return true; }");
        Chart::waitUntil($page, "{$chart}.tooltip.opacity > 0 && {$chart}.tooltip.body.length === 3");

        $lines = json_decode((string) $page->script("() => JSON.stringify({$chart}.tooltip.body.map((b) => b.lines.join(' ')))"), true, 512, JSON_THROW_ON_ERROR);

        expect($lines)->toBe(['Spent: €200.00', 'Collected: €50.00', 'Debt: €150.00']);
        $page->assertNoJavaScriptErrors();
    }, 250);
});

test('an order saved while the report is open appears on its own, without a reload', function () {
    $page = visit(route('customers.report', $this->customer))->assertNoJavaScriptErrors();
    reportWaitForChart($page);
    $page->assertSeeIn('@report-kpi-spent', '390.50');
    $page->script('() => { window.__notReloaded = true; document.querySelector("[data-test=report-chart-data]").open = true; return true; }');

    Report::order($this->customer, Chart::today()->setTime(0, 1)->format('Y-m-d H:i:s'), '39.50');

    // The page polls every 5 s; each in-page wait must stay under Playwright's own 5 s limit.
    $appeared = false;
    for ($attempt = 0; $attempt < 4 && ! $appeared; $attempt++) {
        $appeared = $page->script("async () => { const end = Date.now() + 4000; while (Date.now() < end) { if (document.querySelector('[data-test=\"report-kpi-spent\"]').textContent.includes('430.00')) { return true; } await new Promise((r) => setTimeout(r, 50)); } return false; }");
    }

    expect($appeared)->toBeTrue();
    Chart::waitUntil($page, Chart::chartJs(REPORT_CANVAS).'.data.datasets[0].data.at(-1) === 39.5');
    $page->assertScript('window.__notReloaded', true)
        // The data table the user had open is still open, with the new figures.
        ->assertScript('document.querySelector("[data-test=report-chart-data]").open', true)
        ->assertScript(REPORT_CREATIONS_JS, 2)
        ->assertScript(reportIsPaintedJs(), true)
        ->assertNoJavaScriptErrors();
});
