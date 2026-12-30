<?php

// Story 0112 -- an open report follows the database: saving an order raises OrderSaved after the commit,
// the listener changes the customer's report revision, and the page's poll redraws when it differs.

use App\Actions\Customers\CustomerReportRevision;
use App\Enums\OrderStatus;
use App\Events\OrderSaved;
use App\Models\Customer;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Customers\CustomerReportUi as Ui;
use Tests\Support\Dashboard\DomainQueryLog;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Ui::today();
    $this->actor = Report::manager();
    $this->customer = Customer::factory()->create();
    $this->revision = app(CustomerReportRevision::class);
});

function reportChartKey(string $html): string
{
    preg_match('/wire:key="(chart-[^"]*)"/', $html, $match);

    return $match[1] ?? '';
}

it('raises the event for a new and for a changed order, naming the customer', function () {
    Event::fake([OrderSaved::class]);

    $order = Report::order($this->customer, '2026-11-14 12:00:00');
    $order->forceFill(['collected_amount' => '1.00'])->save();

    Event::assertDispatchedTimes(OrderSaved::class, 2);
    Event::assertDispatched(OrderSaved::class, fn (OrderSaved $event): bool => $event->customerId === $this->customer->id);
    expect(is_subclass_of(OrderSaved::class, ShouldDispatchAfterCommit::class))->toBeTrue();
});

it('changes the revision of that customer only, once the order is committed', function () {
    $other = Customer::factory()->create();
    $before = $this->revision->current($this->customer->id);
    $otherBefore = $this->revision->current($other->id);

    DB::transaction(function () use ($before): void {
        Report::order($this->customer, '2026-11-14 12:00:00');

        expect($this->revision->current($this->customer->id))->toBe($before);
    });

    expect($this->revision->current($this->customer->id))->not->toBe($before)
        ->and($this->revision->current($other->id))->toBe($otherBefore);
});

it('does not change the revision when the order is rolled back', function () {
    $before = $this->revision->current($this->customer->id);

    try {
        DB::transaction(function (): void {
            Report::order($this->customer, '2026-11-14 12:00:00');

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($this->revision->current($this->customer->id))->toBe($before);
});

it('never lets a failing cache break the order', function () {
    Cache::shouldReceive('forever')->atLeast()->once()->andThrow(new RuntimeException('cache down'));

    $order = Report::order($this->customer, '2026-11-14 12:00:00');

    expect($order->exists)->toBeTrue();
});

it('shows a new order in the tiles, the table and the chart on the next poll', function () {
    Report::order($this->customer, '2026-11-13 12:00:00', total: '100.00');
    $component = Ui::component($this->customer);
    $key = reportChartKey($component->html());

    $order = Report::order($this->customer, '2026-11-14 12:00:00', total: '25.50');
    $component->call('refreshIfChanged');

    expect($component->html())->toContain('report-orders-row-'.$order->id)->toContain('125.50')
        ->and(reportChartKey($component->html()))->not->toBe($key);
});

it('replaces the no-orders message when the first order arrives', function () {
    $component = Ui::component($this->customer);
    expect($component->html())->toContain('report-no-orders')->toContain('wire:poll.5s="refreshIfChanged"');

    Report::order($this->customer, '2026-11-14 12:00:00');
    $component->call('refreshIfChanged');

    expect($component->html())->not->toContain('report-no-orders')->toContain('report-orders-table');
});

it('follows a change of status', function () {
    $order = Report::order($this->customer, '2026-11-14 12:00:00', total: '100.00');
    $component = Ui::component($this->customer);

    $order->forceFill(['status' => OrderStatus::Cancelled])->save();
    $component->call('refreshIfChanged');

    expect($component->html())->not->toContain('report-orders-row-'.$order->id);
});

it('reads no order and renders nothing when nothing changed, whatever other customers buy', function () {
    Report::order($this->customer, '2026-11-14 12:00:00');
    $component = Ui::component($this->customer);
    Report::order(Customer::factory()->create(), '2026-11-14 12:00:00');

    $queries = DomainQueryLog::capture(fn () => $component->call('refreshIfChanged'));

    expect(DomainQueryLog::total($queries))->toBe(0)
        ->and($component->effects)->not->toHaveKey('html');
});

it('redraws the chart when the same period is applied again after a new order', function () {
    Report::order($this->customer, '2026-11-13 12:00:00');
    $component = Ui::component($this->customer);
    $key = reportChartKey($component->html());

    $component->call('applyPreset', 'last_30_days');
    expect(reportChartKey($component->html()))->toBe($key);

    Report::order($this->customer, '2026-11-14 12:00:00');
    $component->call('applyPreset', 'last_30_days');
    expect(reportChartKey($component->html()))->not->toBe($key);
});

it('shows and logs nothing new once the permission is taken away', function () {
    $component = Ui::component($this->customer);
    $this->actor->revokePermissionTo('orders.view');
    $this->actingAs($this->actor->fresh());
    Report::order($this->customer, '2026-11-14 12:00:00');

    Log::spy();

    $component->call('refreshIfChanged')->assertOk();

    expect($component->effects)->not->toHaveKey('html');
    Log::shouldNotHaveReceived('warning');
});

it('sends half-typed dates along with a poll without refusing or logging, once the permission is gone', function () {
    Report::order($this->customer, '2026-11-14 12:00:00');
    $component = Ui::component($this->customer);
    $this->actor->revokePermissionTo('orders.view');
    $this->actingAs($this->actor->fresh());
    Log::spy();

    $component->update(calls: [['method' => 'refreshIfChanged', 'params' => [], 'path' => '']], updates: ['draftFrom' => '2026-11-01'])->assertOk();

    Log::shouldNotHaveReceived('warning');
});

it('still draws a change of grouping that travels with a poll', function () {
    Report::order($this->customer, '2026-11-14 12:00:00');
    $component = Ui::component($this->customer);

    $component->update(calls: [['method' => 'refreshIfChanged', 'params' => [], 'path' => '']], updates: ['granularity' => 'month']);

    expect($component->effects)->toHaveKey('html')
        ->and(reportChartKey($component->html()))->toStartWith('chart-month');
});

it('draws a preset that shares its request with a poll, in either order', function (array $methods) {
    Report::order($this->customer, '2026-11-14 12:00:00');
    $component = Ui::component($this->customer);

    $component->update(calls: array_map(fn (string $method): array => ['method' => $method, 'params' => $method === 'applyPreset' ? ['this_year'] : [], 'path' => ''], $methods));

    expect($component->effects)->toHaveKey('html')
        ->and(reportChartKey($component->html()))->toStartWith('chart-month2026-01-01');
})->with([
    'poll first' => [['refreshIfChanged', 'applyPreset']],
    'poll last' => [['applyPreset', 'refreshIfChanged']],
]);

it('finds the customer of an order loaded without that column', function () {
    $order = Report::order($this->customer, '2026-11-14 12:00:00');
    $before = $this->revision->current($this->customer->id);

    Order::query()->select(['id', 'status'])->findOrFail($order->id)->forceFill(['status' => OrderStatus::Processing])->save();

    expect($order->fresh()->status)->toBe(OrderStatus::Processing)
        ->and($this->revision->current($this->customer->id))->not->toBe($before);
});
