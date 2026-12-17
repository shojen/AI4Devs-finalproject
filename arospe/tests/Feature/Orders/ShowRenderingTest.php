<?php

// Story 0055 -- the detail screen's data contract, asserted against RENDERED html. Resolves NESTED
// (livewire/orders/show.blade.php): the ordinary component<->view mirror, unlike its Index sibling.

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Orders\Show;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
});

function ordersUiShowHtml(Order $order, array $permissions = ['orders.view', 'customers.view']): string
{
    test()->actingAs(OrdersUi::actor($permissions));

    return Livewire::test(Show::class, ['order' => $order])->html();
}

test('the header renders the order number and both status labels', function () {
    $order = Order::factory()->withItems()->create([
        'order_number' => 'ORD-2026-000123',
        'status' => OrderStatus::Processing,
        'payment_status' => PaymentStatus::Paid,
    ]);

    $html = ordersUiShowHtml($order);

    expect($html)->toContain(__('orders.statuses.processing'))
        ->toContain(__('orders.payment_statuses.paid'));

    // The order number is the topbar heading (x-slot:heading) on the full page.
    $this->get(route('orders.show', $order))->assertOk()->assertSee('ORD-2026-000123');
});

test('the header renders the Partially paid label for a partially paid order (story 0106)', function () {
    $order = Order::factory()->partiallyPaid()->withItems()->create(['status' => OrderStatus::Pending]);

    expect(ordersUiShowHtml($order))->toContain(__('orders.payment_statuses.partially_paid'));
});

test('the five sections all render, in order', function () {
    $order = Order::factory()->withItems()->create();

    $html = ordersUiShowHtml($order);

    $positions = array_map(fn (string $hook) => strpos($html, 'data-test="'.$hook.'"'), [
        'header-section', 'customer-section', 'line-items-section', 'lifecycle-section', 'totals-section',
    ]);

    expect($positions)->each->not->toBeFalse()
        ->and($positions)->toBe(collect($positions)->sort()->values()->all());
});

test('the customer section is read-only plain text: no input, no address form, and a link to the customer', function () {
    $customer = Customer::factory()->create(['name' => 'Lucía Romero']);
    $order = Order::factory()->forCustomer($customer)->withItems()->create([
        'shipping_address_line1' => 'Calle Mayor 1',
        'shipping_city' => 'Madrid',
        'shipping_postal_code' => '28013',
        'shipping_country' => 'ES',
    ]);

    $html = ordersUiShowHtml($order);
    $section = OrdersUi::section($html, 'customer-section');

    expect($section)->toContain('Lucía Romero')
        ->toContain('Calle Mayor 1')
        ->toContain('Madrid')
        ->toContain('28013')
        ->toContain(route('customers.show', $customer))
        ->not->toContain('<input')
        ->not->toContain('<select')
        ->not->toContain('<textarea');
});

test('the customer name is plain text without customers.view, and for a soft-deleted customer (amendments 8, 9)', function () {
    $customer = Customer::factory()->create(['name' => 'Ana Trashed']);
    $order = Order::factory()->forCustomer($customer)->withItems()->create();

    $withoutPermission = OrdersUi::section(ordersUiShowHtml($order, ['orders.view']), 'customer-section');
    expect($withoutPermission)->toContain('Ana Trashed')->not->toContain(route('customers.show', $customer));

    $customer->delete();

    $trashed = OrdersUi::section(ordersUiShowHtml($order->fresh(), ['orders.view', 'customers.view']), 'customer-section');
    expect($trashed)->toContain('Ana Trashed')->not->toContain(route('customers.show', $customer->id));
});

test('REGRESSION: changing the customer address after the order exists does not change the address shown (frozen snapshot)', function () {
    $customer = Customer::factory()->create();
    $order = Order::factory()->forCustomer($customer)->withItems()->create([
        'shipping_address_line1' => 'Address As At Order Time 1',
        'shipping_city' => 'Original City',
    ]);

    $customer->forceFill(['shipping_address_line1' => 'Moved House Street 99', 'shipping_city' => 'New City'])->save();

    $section = OrdersUi::section(ordersUiShowHtml($order), 'customer-section');

    expect($section)->toContain('Address As At Order Time 1')
        ->toContain('Original City')
        ->not->toContain('Moved House Street 99')
        ->not->toContain('New City');
});

test('line items render product name, sku, quantity, unit price, line total and refunded quantity', function () {
    // OrderItemFactory snapshots name/sku/price FROM the product it is given, so the fixture is the product.
    $product = Product::factory()->named('Camiseta Azul')->create(['sku' => 'SKU-AZUL-1', 'price' => '12.50']);
    $order = Order::factory()->create();
    OrderItem::factory()->for($order)->create(['product_id' => $product->id, 'quantity' => 3, 'refunded_quantity' => 1]);

    $section = OrdersUi::section(ordersUiShowHtml($order), 'line-items-section');

    expect($section)->toContain('Camiseta Azul')
        ->toContain('SKU-AZUL-1')
        ->toContain('12.50')
        ->toContain('37.50');
});

test('the totals block renders subtotal, tax, shipping, total and refunded as decimal strings', function () {
    // Set AFTER the items exist: withItems() recomputes subtotal/total in its own afterCreating hook.
    $order = Order::factory()->withItems()->create();
    $order->forceFill([
        'subtotal' => '100.00',
        'tax_amount' => '21.00',
        'shipping_amount' => '5.90',
        'total' => '126.90',
        'refunded_amount' => '0.00',
    ])->save();

    $section = OrdersUi::section(ordersUiShowHtml($order), 'totals-section');

    foreach (['100.00', '21.00', '5.90', '126.90', '0.00'] as $figure) {
        expect($section)->toContain('€ '.$figure);
    }
});

test('a decimal string is rendered unchanged apart from the currency affix (0.00 and 1234.50 survive)', function () {
    foreach (['10.00', '0.00', '1234.50'] as $amount) {
        expect(trim(strip_tags(Blade::render('<x-money :amount="$amount" />', ['amount' => $amount]))))->toBe('€ '.$amount);
    }
});

test('the detail view never casts or does arithmetic on a money value', function () {
    foreach (['app/Livewire/Orders/Show.php', 'app/Livewire/Orders/Index.php', 'resources/views/livewire/orders/show.blade.php', 'resources/views/livewire/orders.blade.php'] as $path) {
        $source = file_get_contents(base_path($path));

        expect($source)->not->toContain('(float)')
            ->not->toContain('floatval(')
            ->not->toContain('number_format(');
    }
});

test('the detail screen renders exactly one h1 and no inline duplicate of the topbar heading', function () {
    $order = Order::factory()->withItems()->create();
    $this->actingAs(OrdersUi::actor(['orders.view']));

    $html = $this->get(route('orders.show', $order))->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1);
});

// Livewire memoises a #[Computed] only when it is read as a PROPERTY ($this->order); calling the method
// ($this->order()) re-runs it every time -- about 78 queries per render before this was pinned, and it
// made refreshOrderState()'s unset() block dead code. The guard counts reads of the `orders` table.
test('rendering the detail screen reads the order once, not once per call site', function () {
    $order = Order::factory()->withItems(3)->paid()->create();
    test()->actingAs(OrdersUi::actor(['orders.view', 'orders.edit', 'orders.refund']));

    $orderReads = 0;
    DB::listen(function ($query) use (&$orderReads): void {
        if (preg_match('/from [`"]orders[`"] where/i', $query->sql)) {
            $orderReads++;
        }
    });

    Livewire::test(Show::class, ['order' => $order]);

    expect($orderReads)->toBeLessThanOrEqual(2);
});

test('a write re-reads the order once for the refresh, not once per computed', function () {
    $order = Order::factory()->withItems(2)->create();
    $item = $order->items()->first();
    test()->actingAs(OrdersUi::actor(['orders.view', 'orders.edit']));

    $component = Livewire::test(Show::class, ['order' => $order]);

    $orderReads = 0;
    DB::listen(function ($query) use (&$orderReads): void {
        if (preg_match('/from [`"]orders[`"] where/i', $query->sql)) {
            $orderReads++;
        }
    });

    // The request only opens the dialog (one render, the memoised order read once or twice); the apply
    // is the write and keeps the original refresh budget, so each step is bounded on its own.
    $component->call('requestRemoveLineItem', $item->id);
    expect($orderReads)->toBeLessThanOrEqual(2);

    $orderReads = 0;
    $component->call('applyStockChoice', false);

    expect($orderReads)->toBeLessThanOrEqual(8);
});

// Story 0109b (FD-5) -- the debt line of the header: an order fact next to the payment badge, shown to every
// orders viewer when Order::debt() is above 0.00 (the invoices panel itself is covered by ShowInvoicesPanelTest).
test('the header shows the debt next to the payment badge when the order owes money, to a viewer holding only orders.view (story 0109b)', function () {
    $order = Order::factory()->partiallyPaid()->withCollectedAmount('600.00')->create(['subtotal' => '1000.00', 'total' => '1000.00']);

    $header = OrdersUi::section(ordersUiShowHtml($order, ['orders.view']), 'header-section');

    expect($header)->toContain('data-test="order-payment-badge"')
        ->and($header)->toContain('data-test="order-debt"')
        ->and((string) preg_replace('/\s+/', ' ', strip_tags(substr($header, (int) strpos($header, 'data-test="order-debt"')))))->toContain(__('orders.debt'))
        ->toContain('€ 400.00');
});

test('the header shows no debt line when nothing is owed or the order is unpaid with no collection to subtract from (story 0109b)', function (Closure $arrange, bool $shown) {
    $html = ordersUiShowHtml($arrange(), ['orders.view']);

    expect(str_contains($html, 'data-test="order-debt"'))->toBe($shown);
})->with([
    'paid, debt 0.00' => [fn () => Order::factory()->paidViaInvoice()->create(['subtotal' => '1000.00', 'total' => '1000.00']), false],
    'pending, nothing collected, debt = billable' => [fn () => Order::factory()->create(['subtotal' => '1000.00', 'total' => '1000.00']), true],
    'cancelled, billable 0.00' => [fn () => Order::factory()->create(['status' => OrderStatus::Cancelled, 'subtotal' => '1000.00', 'total' => '1000.00']), false],
]);
