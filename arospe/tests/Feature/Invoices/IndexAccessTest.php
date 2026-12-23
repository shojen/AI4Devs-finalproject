<?php

// Story 0110 (T-2) -- who may open Billing: route and component gates, the sidebar item and the
// middleware of the route (FD-1, FD-11, FD-12). Phase 3 red step: route, component and sidebar item
// do not exist yet.

use App\Livewire\Invoices\Index;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;

beforeEach(function () {
    BillingList::prepare();
});

test('a guest is sent to the login page', function () {
    $this->get('/invoices')->assertRedirect(route('login'));
});

test('a user without invoices.view gets a 403 on the route and from the component, whatever else they hold', function (array $permissions) {
    BillingList::actor($permissions);

    $this->get(route('invoices.index'))->assertForbidden();
    Livewire::test(Index::class)->assertForbidden();
})->with([
    'nothing' => [[]],
    'orders.view' => [['orders.view']],
    'send and collect' => [['invoices.send', 'invoices.collect', 'invoices.create']],
    'settings' => [['invoice-settings.view', 'invoice-settings.manage']],
]);

test('a user with invoices.view opens the page', function () {
    BillingList::actor(['invoices.view']);

    $this->get(route('invoices.index'))->assertOk()->assertSee(__('invoices.index.title'));
    Livewire::test(Index::class)->assertOk();
});

test('the sidebar shows Billing only to holders of invoices.view', function () {
    BillingList::actor(['orders.view']);
    $this->get(route('orders.index'))->assertOk()
        ->assertDontSee('data-test="sidebar-link-invoices"', false);

    BillingList::actor(['invoices.view']);
    $this->get(route('dashboard'))->assertOk()
        ->assertSee('data-test="sidebar-link-invoices"', false)
        ->assertSee(__('navigation.items.invoices'));
});

test('the sidebar item is a bare top-level entry right after Orders, gated exactly like the route', function () {
    $items = config('modules.items');
    $keys = array_keys($items);
    $route = Route::getRoutes()->getByName('invoices.index');

    expect($items)->toHaveKey('invoices')
        ->and($keys[array_search('orders', $keys, true) + 1])->toBe('invoices')
        ->and($items['invoices']['group'])->toBeNull()
        ->and($items['invoices']['cluster'])->toBeNull()
        ->and($items['invoices']['route'])->toBe('invoices.index')
        ->and($items['invoices']['icon'])->toBe('receipt-percent')
        ->and($items['invoices']['label'])->toBe('navigation.items.invoices')
        ->and($items['invoices']['permissions'])->toBe(['invoices.view'])
        ->and($items['invoices']['current_when'])->toBe('invoices.index')
        ->and($route->gatherMiddleware())->toContain('can:invoices.view');
});

test('the Billing item is not highlighted on the download route (exact current_when)', function () {
    expect(config('modules.items.invoices.current_when'))->not->toContain('*');
});

test('the Billing route carries auth and verified but not the download throttle, which the download route keeps', function () {
    $list = Route::getRoutes()->getByName('invoices.index')->gatherMiddleware();
    $download = Route::getRoutes()->getByName('invoices.download')->gatherMiddleware();

    expect($list)->toContain('auth')->toContain('verified')
        ->and($list)->not->toContain('throttle:invoice-downloads')
        ->and($download)->toContain('throttle:invoice-downloads');
});

test('opening and filtering Billing does not consume the download throttle budget', function () {
    BillingList::actor(['invoices.view']);

    for ($i = 0; $i < 35; $i++) {
        $this->get(route('invoices.index'))->assertOk();
    }
});
