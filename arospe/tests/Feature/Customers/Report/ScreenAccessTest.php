<?php

// Story 0112 -- who may open the customer report, and what a tampered request gets (T-9..T-11, T-18).

use App\Livewire\Customers\Index;
use App\Livewire\Customers\Report as ReportScreen;
use App\Livewire\Customers\Show;
use App\Models\Customer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Customers\CustomerReportUi as Ui;
use Tests\Support\Dashboard\DashboardUi as Dom;
use Tests\Support\Dashboard\DomainQueryLog;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Ui::today();
});

// T-9
it('offers the report in the list and in the detail to whoever may read it', function (string $who) {
    $who === 'manager' ? Report::manager() : Report::superAdmin();
    $customer = Customer::factory()->create(['name' => 'Ana Gil']);
    $url = route('customers.report', $customer);

    $list = Livewire::test(Index::class)->html();
    $detail = Livewire::test(Show::class, ['customer' => $customer])->html();

    expect(Dom::attribute($list, 'report-customer-'.$customer->id, 'href'))->toBe($url)
        ->and(Dom::attribute($list, 'report-customer-'.$customer->id, 'aria-label'))->toContain('Ana Gil')
        ->and(Dom::attribute($detail, 'customer-report-link', 'href'))->toBe($url);
})->with(['manager', 'super admin']);

it('does not offer it without the orders permission', function () {
    Report::manager(['customers.view']);
    $customer = Customer::factory()->create();

    expect(Livewire::test(Index::class)->html())->not->toContain('report-customer-')
        ->and(Livewire::test(Show::class, ['customer' => $customer])->html())->not->toContain('customer-report-link');
});

// T-10
it('refuses the address and logs it once without the orders permission', function () {
    ['customer' => $customer] = Ui::fixture();
    Report::manager(['customers.view']);
    Log::spy();

    $response = $this->get(route('customers.report', $customer))->assertForbidden();

    expect($response->getContent())->not->toContain('360.00');
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context['ability'] === 'viewReport' && $context['target_id'] === $customer->id,
    );
});

it('refuses a direct mount without the orders permission', function () {
    Report::manager(['customers.view']);

    Livewire::test(ReportScreen::class, ['customer' => Customer::factory()->create()])->assertForbidden();
});

it('refuses someone who may only see orders, and a guest', function () {
    $customer = Customer::factory()->create();

    $this->get(route('customers.report', $customer))->assertRedirect(route('login'));

    Report::manager(['orders.view']);
    $this->get(route('customers.report', $customer))->assertForbidden();
});

it('opens for a manager', function () {
    Report::manager();
    ['customer' => $customer] = Ui::fixture();

    $this->get(route('customers.report', $customer))->assertOk()->assertSee('Report: Lucía Marín')->assertSee('360.00');
});

// T-11
it('answers not found for a deleted or unknown customer', function () {
    Report::manager();
    $deleted = Customer::factory()->create();
    $deleted->delete();

    $this->get(route('customers.report', $deleted))->assertNotFound();
    $this->get('/customers/019a0000-0000-7000-8000-000000000000/report')->assertNotFound();
});

it('answers forbidden, not not-found, for a deleted customer without the orders permission', function () {
    Report::manager(['customers.view']);
    $deleted = Customer::factory()->create();
    $deleted->delete();

    $this->get(route('customers.report', $deleted))->assertForbidden();
});

it('stops answering once the customer is deleted', function (string $method, array $arguments) {
    Report::manager();
    ['customer' => $customer] = Ui::fixture();
    $component = Ui::component($customer);
    $customer->delete();

    $component->call($method, ...$arguments)->assertNotFound();
})->with([
    'preset' => ['applyPreset', ['last_7_days']],
    'range' => ['applyRange', []],
    'refresh' => ['$refresh', []],
]);

it('stops answering once the permission is taken away', function () {
    $actor = Report::manager();
    $component = Ui::component(Ui::fixture()['customer']);
    $actor->revokePermissionTo('orders.view');
    $this->actingAs($actor->fresh());

    $component->call('applyPreset', 'last_7_days')->assertForbidden();
});

// T-18
it('refuses to be pointed at another customer', function () {
    Report::manager();

    Ui::component(Ui::fixture()['customer'])->set('customerId', Customer::factory()->create()->id);
})->throws(CannotUpdateLockedPropertyException::class);

it('refuses client writes to the chart properties', function (string $property, mixed $value) {
    Report::manager();

    Ui::chart(Ui::fixture()['customer'])->set($property, $value);
})->with([
    ['customerId', 'x'], ['from', '2026-01-01'], ['to', '2026-01-01'], ['granularity', 'year'], ['hasOrders', false],
])->throws(CannotUpdateLockedPropertyException::class);

it('refuses a non-text or nested write', function (string $path, mixed $value) {
    Report::manager();

    Ui::component(Ui::fixture()['customer'])->set($path, $value)->assertStatus(422);
})->with([
    ['from', ['2026-01-01']], ['to', 5], ['granularity', ['day']], ['draftFrom', ['x']], ['draftTo', ['x']],
    ['from.x', '2026-01-01'], ['draftFrom.x', '2026-01-01'],
]);

it('renders an empty chart card, with no query and no log, for someone who may not read the report', function () {
    ['customer' => $customer] = Ui::fixture();
    Report::manager();
    $component = Ui::chart($customer);
    Report::manager(['customers.view']);
    Log::spy();

    $queries = DomainQueryLog::capture(function () use ($component): void {
        $component->call('$refresh')->assertOk();
    }, ['orders', 'customers']);

    expect(DomainQueryLog::total($queries))->toBe(0)
        ->and($component->html())->not->toContain('data-config')->not->toContain('100.00');
    Log::shouldNotHaveReceived('warning');
});
