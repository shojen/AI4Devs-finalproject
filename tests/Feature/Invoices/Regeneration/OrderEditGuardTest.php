<?php

// Story 0108 (T-11, T-12, T-13, T-14, T-28; U-10, FD-2) -- a line edit that would leave the order's billable (total - refunded) below
// what the customer already paid is refused on `items` before any stock moves; equality is accepted; orders with nothing collected
// are never refused; the existing guards' messages win when they also apply.

use App\Actions\Invoices\AssertOrderEditKeepsCollectedCovered;
use App\Actions\Orders\AddOrderItem;
use App\Actions\Orders\RemoveOrderItem;
use App\Actions\Orders\UpdateOrderItemQuantity;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\OrderNotEditableException;
use App\Models\Order;
use App\Models\Product;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    Numbering::actingWith('orders.edit');
});

/**
 * The boundary of the guard: [tax rate, refunded, resulting subtotal, accepted]. The resulting billable is 600.01, 600.00 and 599.99
 * (and 700.01, 700.00, 699.99 with 100.00 refunded), with and without 21 % tax.
 */
dataset('guard_boundaries', [
    'no tax, 600.01' => [null, '0.00', '600.01', true],
    'no tax, 600.00' => [null, '0.00', '600.00', true],
    'no tax, 599.99' => [null, '0.00', '599.99', false],
    '21 %, 600.01' => ['21.000', '0.00', '495.88', true],
    '21 %, 600.00' => ['21.000', '0.00', '495.87', true],
    '21 %, 599.99' => ['21.000', '0.00', '495.86', false],
    'no tax, refunded, 700.01' => [null, '100.00', '700.01', true],
    'no tax, refunded, 700.00' => [null, '100.00', '700.00', true],
    'no tax, refunded, 699.99' => [null, '100.00', '699.99', false],
    '21 %, refunded, 700.01' => ['21.000', '100.00', '578.52', true],
    '21 %, refunded, 700.00' => ['21.000', '100.00', '578.51', true],
    '21 %, refunded, 699.99' => ['21.000', '100.00', '578.50', false],
]);

test('an edit leaving the billable at or above the collected amount is accepted, below it is refused on items with the collected amount named and no stock moved (T-11, T-12)', function (?string $taxRate, string $refunded, string $subtotal, bool $accepted, string $action) {
    ['order' => $order, 'apply' => $apply] = Regenerating::collectedOrderEditedTo($action, $taxRate, $refunded, $subtotal);
    $stock = Regenerating::stock();
    $before = Collecting::snapshot($order);

    $errors = Collecting::errors($apply);

    if ($accepted) {
        expect($errors)->toBe([])
            ->and($order->fresh()->subtotal)->toBe($subtotal)
            ->and(bccomp($order->fresh()->billableAmount(), '600.00', 2))->toBeGreaterThanOrEqual(0);

        return;
    }

    expect(array_keys($errors))->toBe(['items'])
        ->and($errors['items'][0])->toContain('600.00')
        ->and($errors['items'][0])->toBe(__('orders.edit.below_collected', ['collected' => '600.00']))
        ->and(Regenerating::stock())->toBe($stock)
        ->and(Collecting::snapshot($order))->toBe($before);
})->with('guard_boundaries')->with(['update', 'remove']);

test('the guard measures the resulting total with the same rounding the recalculation persists (T-12)', function () {
    ['order' => $order, 'apply' => $apply] = Regenerating::collectedOrderEditedTo('update', '21.000', '0.00', '495.87');

    $apply();

    $fresh = $order->fresh();

    expect($fresh->total)->toBe('600.00')
        ->and($fresh->billableAmount())->toBe('600.00')
        ->and(bccomp($fresh->billableAmount(), (string) $fresh->collected_amount, 2))->toBe(0);
});

test('adding a line is never refused by the guard and marks the order out of date (T-11)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($order, '600.00', true);
    $product = Product::factory()->create(['price' => '10.00', 'stock' => 5]);

    app(AddOrderItem::class)($order->fresh(), $product->id, null, 2);

    expect($order->fresh()->total)->toBe('1020.00')
        ->and($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
});

test('an order with no invoice, with only uncollected invoices or cancelled is never refused by the guard (T-13)', function (string $state) {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);

    match ($state) {
        'no invoice' => null,
        'only uncollected invoices' => Correcting::invoice($order, '600.00'),
        'cancelled' => (function () use ($order): void {
            Correcting::invoice($order, '600.00', true);
            $order->fresh()->forceFill(['status' => OrderStatus::Cancelled])->save();
        })(),
    };

    app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 1)->id);

    expect($order->fresh()->total)->toBe('600.00');
})->with(['no invoice', 'only uncollected invoices', 'cancelled']);

test('a legacy paid order without invoices can be edited down and its collected amount follows its billable amount (T-13, FD-10)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']], overrides: ['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);

    app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 1)->id);

    expect($order->fresh()->total)->toBe('600.00')
        ->and((string) $order->fresh()->collected_amount)->toBe('600.00')
        ->and($order->fresh()->invoice_out_of_date_at)->toBeNull();
});

test('while already out of date an edit below the collected amount is still refused, raising back is allowed and only regeneration clears the mark (T-14)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    Correcting::invoice($order, '600.00', true);
    $plate = Correcting::line($order, 1);
    app(UpdateOrderItemQuantity::class)($order->fresh(), $plate->id, 1);
    $marked = $order->fresh()->invoice_out_of_date_at;
    $this->travel(5)->minutes();

    $errors = Collecting::errors(fn () => app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 0)->id));

    expect($marked)->not->toBeNull()
        ->and(array_keys($errors))->toBe(['items']);

    app(UpdateOrderItemQuantity::class)($order->fresh(), $plate->id, 4);

    expect($order->fresh()->total)->toBe('1000.00')
        ->and($order->fresh()->invoice_out_of_date_at->equalTo($marked))->toBeTrue();
});

test('the existing guards\' messages win over below_collected: not editable, last line, quantity below refunded (T-28)', function () {
    $shipped = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']], overrides: ['status' => OrderStatus::Shipped]);
    Correcting::invoice($shipped, '1000.00', true);

    expect(fn () => app(UpdateOrderItemQuantity::class)($shipped->fresh(), Correcting::line($shipped, 0)->id, 1))->toThrow(OrderNotEditableException::class);

    $single = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($single, '600.00', true);
    $last = Collecting::errors(fn () => app(RemoveOrderItem::class)($single->fresh(), Correcting::line($single)->id));

    expect(array_keys($last))->toBe(['order_item_id']);

    $refunded = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($refunded, '1000.00', true);
    DB::table('order_items')->where('id', Correcting::line($refunded)->id)->update(['refunded_quantity' => 5]);
    $below = Collecting::errors(fn () => app(UpdateOrderItemQuantity::class)($refunded->fresh(), Correcting::line($refunded)->id, 3));

    expect(array_keys($below))->toBe(['quantity']);
});

test('the guard action refuses on items with the collected amount, accepts equality and ignores uncollected orders when called directly (FD-2)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($order, '600.00', true);
    $guard = app(AssertOrderEditKeepsCollectedCovered::class);

    $run = fn (string $delta): array => Collecting::errors(fn () => DB::transaction(function () use ($order, $guard, $delta): void {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        $guard($locked, $delta);
    }));

    expect($run('-400.00'))->toBe([])
        ->and(array_keys($run('-400.01')))->toBe(['items'])
        ->and($run('250.00'))->toBe([]);

    $free = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($free, '600.00');

    expect(Collecting::errors(fn () => DB::transaction(function () use ($free, $guard): void {
        $guard(Order::query()->lockForUpdate()->findOrFail($free->id), '-999.00');
    })))->toBe([]);
});

test('a drifted stored subtotal cannot slip an edit below the collected amount past the early check: the recomputed total is asserted and nothing persists (S-2)', function (string $action) {
    $order = Correcting::order([['Mug', 'MUG-1', 10, '100.00']]);
    Correcting::invoice($order, '600.00', true);
    DB::table('orders')->where('id', $order->id)->update(['subtotal' => '1500.00', 'total' => '1500.00']);
    $line = Correcting::line($order);
    $stock = Regenerating::stock();
    $before = Collecting::snapshot($order);

    $errors = Collecting::errors(fn () => app(UpdateOrderItemQuantity::class)($order->fresh(), $line->id, 5));

    expect(array_keys($errors))->toBe(['items'])
        ->and($errors['items'][0])->toBe(__('orders.edit.below_collected', ['collected' => '600.00']))
        ->and(Regenerating::stock())->toBe($stock)
        ->and(Collecting::snapshot($order))->toBe($before)
        ->and((int) DB::table('order_items')->where('id', $line->id)->value('quantity'))->toBe(10);
})->with(['update']);

test('the refusal message exists in both locales (T-11)', function (string $locale) {
    app()->setLocale($locale);

    expect(__('orders.edit.below_collected', ['collected' => '600.00']))->toContain('600.00')
        ->and(__('orders.edit.below_collected', ['collected' => '600.00']))->not->toStartWith('orders.edit');
})->with(['en', 'es']);
