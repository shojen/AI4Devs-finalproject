<?php

// Story 0106a (R-1) -- a refused write on the order detail re-renders the page, whatever the action did to the memoised
// order: the actions `refresh()` the instance they receive, which drops the invoice-total aggregate, and the "Mark as paid"
// predicates (button and dialog notice) must still evaluate on a pending order that owes money.

use App\Livewire\Orders\Show;
use App\Models\Order;
use App\Models\Product;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    $this->actingAs(OrdersUi::actor(['orders.view', 'orders.edit', 'orders.refund', 'invoices.collect', 'invoices.create']));
});

test('a refused add of a line item re-renders the detail of a pending order that owes money (R-1)', function () {
    $order = Order::factory()->withItems(1)->create();
    $product = Product::factory()->active()->create();

    Livewire::test(Show::class, ['order' => $order])
        ->set('newProductId', $product->id)
        ->set('newQuantity', '')
        ->call('addLineItem')
        ->assertHasErrors(['quantity'])
        ->assertOk();

    expect($order->items()->count())->toBe(1);
});

test('a refused quantity change re-renders the detail of a pending order that owes money (R-1)', function () {
    $order = Order::factory()->withItems(1)->create();
    $item = $order->items()->firstOrFail();

    Livewire::test(Show::class, ['order' => $order])
        ->set('editingQuantities', [$item->id => 0])
        ->call('requestQuantityChange', $item->id)
        ->call('applyStockChoice', false)
        ->assertOk();

    expect($item->fresh()->quantity)->toBe($item->quantity);
});

test('a refused removal of the last line re-renders the detail of a pending order that owes money (R-1)', function () {
    $order = Order::factory()->withItems(1)->create();
    $item = $order->items()->firstOrFail();

    Livewire::test(Show::class, ['order' => $order])
        ->call('requestRemoveLineItem', $item->id)
        ->call('applyStockChoice', false)
        ->assertOk();

    expect($order->items()->count())->toBe(1);
});

test('a refused refund re-renders the detail of a pending order that owes money (R-1)', function () {
    $order = Order::factory()->withItems(1)->create();
    $item = $order->items()->firstOrFail();

    Livewire::test(Show::class, ['order' => $order])
        ->set('refundQuantities', [$item->id => 1])
        ->call('recordRefund')
        ->assertOk();

    expect($order->fresh()->refunded_amount)->toBe('0.00');
});
