<?php

// Story 0113 -- a typed quantity that no int can hold never ends in a 500 on the order detail. PHP 8.5 warns
// on such an `(int)` cast and Laravel turns the warning into an ErrorException. Three inputs are covered:
// the add-line quantity, the edited line quantity and the partial stock return of a refund. Refusals stay the
// actions' own; ordinary values keep the result they had before the guard.

use App\Enums\OrderStatus;
use App\Livewire\Orders\Show;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Refund;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    test()->actingAs(OrdersUi::actor(['orders.view', 'orders.edit', 'orders.refund']));
});

dataset('quantities above any int', [
    'twenty nines' => ['99999999999999999999'],
    'exponent to infinity' => ['1e999'],
    'exponent above int' => ['1e20'],
    'float above int' => [1e20],
    'int max plus one' => ['9223372036854775808'],
]);

/**
 * An open order with one line of a stock-tracked product.
 *
 * @return array{0: Order, 1: OrderItem, 2: Product}
 */
function castGuardOrder(int $quantity = 5): array
{
    $product = Product::factory()->active()->create(['stock' => 10, 'price' => '1.00']);
    $order = Order::factory()->create();
    $item = OrderItem::factory()->for($order)->create(['product_id' => $product->id, 'quantity' => $quantity]);

    return [$order, $item, $product];
}

/**
 * A line whose catalog variant was deleted, so a quantity change saves directly with no stock dialog.
 */
function castGuardOrphan(Order $order, Product $product): OrderItem
{
    return OrderItem::factory()->for($order)->orphanedVariant()->create(['product_id' => $product->id, 'quantity' => 2]);
}

/**
 * Everything a refused quantity must leave alone.
 *
 * @return array<string, mixed>
 */
function castGuardSnapshot(Order $order): array
{
    return [
        'order' => $order->fresh()->getAttributes(),
        'items' => OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        'stock' => Product::query()->orderBy('id')->pluck('stock', 'id')->all(),
        'refunds' => Refund::query()->count(),
    ];
}

function castGuardAdd(Order $order, Product $product, mixed $typed): Testable
{
    return Livewire::test(Show::class, ['order' => $order])
        ->set('newProductId', $product->id)
        ->set('newQuantity', $typed)
        ->call('addLineItem');
}

function castGuardChange(Order $order, OrderItem $item, mixed $typed): Testable
{
    return Livewire::test(Show::class, ['order' => $order])
        ->set("editingQuantities.{$item->id}", $typed)
        ->call('requestQuantityChange', $item->id);
}

/**
 * Refund 2 units of the only line of a paid order, typing a partial stock return.
 *
 * @return array{0: Testable, 1: Order, 2: Product, 3: array<string, mixed>}
 */
function castGuardRefund(mixed $typedReturn, mixed $refunded = 2, string $mode = 'partial'): array
{
    $order = Order::factory()->paid()->create(['status' => OrderStatus::Processing]);
    $product = Product::factory()->create(['stock' => 10, 'price' => '10.00']);
    $item = OrderItem::factory()->for($order)->create(['product_id' => $product->id, 'quantity' => 4]);
    Correcting::settleLegacyGoods($order);
    $before = castGuardSnapshot($order);

    $component = Livewire::test(Show::class, ['order' => $order])
        ->call('openRefundModal')
        ->set('refundQuantities', [$item->id => $refunded])
        ->set('refundStockReturn', $mode)
        ->set('refundStockQuantities', [$item->id => $typedReturn])
        ->call('recordRefund');

    return [$component, $order, $product, $before];
}

// --- Adding a line ---

test('adding a line with an unrepresentable quantity shows the maximum error and writes nothing', function (mixed $typed) {
    [$order, , $product] = castGuardOrder();
    $before = castGuardSnapshot($order);

    castGuardAdd($order, $product, $typed)->assertHasErrors(['quantity' => 'max']);

    expect(castGuardSnapshot($order))->toBe($before);
})->with('quantities above any int');

test('adding a line below the minimum or one unit above the maximum is refused and writes nothing', function (string $typed, string $rule) {
    [$order, , $product] = castGuardOrder();
    $before = castGuardSnapshot($order);

    castGuardAdd($order, $product, $typed)->assertHasErrors(['quantity' => $rule]);

    expect(castGuardSnapshot($order))->toBe($before);
})->with([
    'minus infinity' => ['-1e999', 'min'],
    'negative' => ['-5', 'min'],
    'zero' => ['0', 'min'],
    'empty' => ['', 'min'],
    'text' => ['abc', 'min'],
    'above the maximum' => ['10001', 'max'],
]);

test('adding a line keeps the result of an ordinary typed quantity', function (mixed $typed, int $added) {
    [$order] = castGuardOrder();
    $other = Product::factory()->active()->create(['stock' => 10, 'price' => '1.00']);

    castGuardAdd($order, $other, $typed)->assertHasNoErrors();

    expect($order->items()->where('product_id', $other->id)->sole()->quantity)->toBe($added)
        ->and($other->fresh()->stock)->toBe(10 - $added);
})->with([
    'plain' => ['3', 3],
    'int' => [3, 3],
    'decimal is truncated' => ['2.9', 2],
    'exponent' => ['1e3', 1000],
    'leading digits' => ['5abc', 5],
    'the maximum' => ['10000', 10000],
]);

// --- Changing a line ---

test('changing a stock-tracked line above the maximum shows the error without opening the stock dialog', function (mixed $typed) {
    [$order, $item] = castGuardOrder();
    $before = castGuardSnapshot($order);

    castGuardChange($order, $item, $typed)
        ->assertHasErrors(['quantity' => __('validation.max.numeric', ['attribute' => 'quantity', 'max' => 10000])])
        ->assertSet('showStockConfirm', false)
        ->assertSet('pendingStockAction', '')
        ->assertSet('pendingItemId', '')
        ->assertSet('pendingQuantity', 0);

    expect(castGuardSnapshot($order))->toBe($before);
})->with('quantities above any int');

test('changing a stock-tracked line one unit above the maximum skips the dialog and the maximum itself opens it', function () {
    [$order, $item] = castGuardOrder();
    $before = castGuardSnapshot($order);

    castGuardChange($order, $item, '10001')
        ->assertHasErrors(['quantity' => __('validation.max.numeric', ['attribute' => 'quantity', 'max' => 10000])])
        ->assertSet('showStockConfirm', false)
        ->assertSet('pendingStockAction', '')
        ->assertSet('pendingItemId', '')
        ->assertSet('pendingQuantity', 0);

    castGuardChange($order, $item, '10000')
        ->assertHasNoErrors()
        ->assertSet('showStockConfirm', true)
        ->assertSet('pendingQuantity', 10000);

    expect(castGuardSnapshot($order))->toBe($before);
});

test('changing a line with no stock target to an unrepresentable quantity is refused', function (mixed $typed) {
    [$order, , $product] = castGuardOrder();
    $orphan = castGuardOrphan($order, $product);
    $before = castGuardSnapshot($order);

    castGuardChange($order, $orphan, $typed)
        ->assertHasErrors(['quantity' => __('validation.max.numeric', ['attribute' => 'quantity', 'max' => 10000])])
        ->assertSet('showStockConfirm', false);

    expect(castGuardSnapshot($order))->toBe($before);
})->with('quantities above any int');

test('minus infinity keeps the flow of any negative quantity: the dialog opens and the action refuses it on apply', function () {
    [$order, $item] = castGuardOrder();
    $before = castGuardSnapshot($order);

    castGuardChange($order, $item, '-1e999')
        ->assertHasNoErrors()
        ->assertSet('showStockConfirm', true)
        ->call('applyStockChoice', true)
        ->assertHasErrors(['quantity' => __('validation.min.numeric', ['attribute' => 'quantity', 'min' => 1])])
        ->assertSet('showStockConfirm', false);

    expect(castGuardSnapshot($order))->toBe($before);
});

test('minus infinity on a line with no stock target is refused at once', function () {
    [$order, , $product] = castGuardOrder();
    $orphan = castGuardOrphan($order, $product);

    castGuardChange($order, $orphan, '-1e999')->assertHasErrors(['quantity' => __('validation.min.numeric', ['attribute' => 'quantity', 'min' => 1])]);

    expect($orphan->fresh()->quantity)->toBe(2);
});

test('changing a stock-tracked line keeps the target of an ordinary typed quantity', function (mixed $typed, int $target) {
    [$order, $item] = castGuardOrder();

    castGuardChange($order, $item, $typed)
        ->assertHasNoErrors()
        ->assertSet('showStockConfirm', true)
        ->assertSet('pendingQuantity', $target);
})->with([
    'plain' => ['4', 4],
    'int' => [4, 4],
    'decimal is truncated' => ['2.9', 2],
    'float is truncated' => [2.9, 2],
    'exponent' => ['1e3', 1000],
    'negative' => ['-5', -5],
    'zero' => ['0', 0],
    'empty' => ['', 0],
    'text' => ['abc', 0],
]);

test('a line with no typed quantity at all is treated as zero', function () {
    [$order, $item] = castGuardOrder();

    Livewire::test(Show::class, ['order' => $order])
        ->set('editingQuantities', [])
        ->call('requestQuantityChange', $item->id)
        ->assertSet('showStockConfirm', true)
        ->assertSet('pendingQuantity', 0);
});

// --- Returning refunded units to stock ---

test('an unrepresentable stock return is clamped to the refunded units', function (mixed $typed) {
    [$component, , $product] = castGuardRefund($typed);

    $component->assertHasNoErrors()->assertSet('showRefundModal', false);

    expect(Refund::query()->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(12);
})->with('quantities above any int');

test('a stock return keeps the result of an ordinary typed quantity', function (mixed $typed, int $returned) {
    [$component, , $product] = castGuardRefund($typed);

    $component->assertHasNoErrors();

    expect($product->fresh()->stock)->toBe(10 + $returned);
})->with([
    'plain' => ['1', 1],
    'decimal is truncated' => ['1.9', 1],
    'exactly the refunded units' => ['2.9', 2],
    'above the refunded units' => ['7', 2],
]);

test('a partial stock return with no unit in total is refused and records no refund', function (mixed $typed) {
    [$component, $order, , $before] = castGuardRefund($typed);

    $component->assertHasErrors('refund')->assertSet('showRefundModal', true);

    expect($component->errors()->first('refund'))->toBe(__('orders.refunds.stock_partial_empty'))
        ->and(castGuardSnapshot($order))->toBe($before);
})->with(['minus infinity' => ['-1e999'], 'negative' => ['-5'], 'empty' => [''], 'text' => ['abc'], 'digits then text' => ['5abc']]);

test('returning every unit ignores an unrepresentable typed stock return', function () {
    [$component, , $product] = castGuardRefund('1e999', 2, 'all');

    $component->assertHasNoErrors();

    expect($product->fresh()->stock)->toBe(12);
});

test('unrepresentable values in both refund fields at once are refused and write nothing', function () {
    [$component, $order, , $before] = castGuardRefund('1e999', '1e999');

    expect($component->errors()->first('refund'))->toBe(__('orders.refunds.nothing_selected'))
        ->and(castGuardSnapshot($order))->toBe($before);
});
