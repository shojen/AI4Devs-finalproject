<?php

// Story 0111 (T-16; Risks: correctness depends on every writer of collected_amount) -- orders driven through the REAL
// actions (create, issue, collect, refund, regenerate, cancel): after every step the report's "owed now" equals the sum of
// the orders' own debts, and total spent equals the sum of their billable amounts.
// Phase 3 TDD red step: the report actions do not exist yet.

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Orders\CreateOrder;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    Report::superAdmin();
});

/**
 * The report's figures against the model's own arithmetic, for every order of the customer.
 */
function assertReportAgreesWithOrders(Customer $customer, string $step): void
{
    $orders = Order::query()->where('customer_id', $customer->id)->get();
    $counted = $orders->reject(fn (Order $order): bool => $order->status === OrderStatus::Cancelled);

    $debt = $orders->reduce(fn (string $carry, Order $order): string => bcadd($carry, $order->status === OrderStatus::Cancelled ? '0.00' : $order->debt(), 2), '0.00');
    $billable = $counted->reduce(fn (string $carry, Order $order): string => bcadd($carry, $order->billableAmount(), 2), '0.00');

    $summary = Report::summary($customer, '2026-06-01', '2026-06-30');

    expect($summary['owedNow'])->toBe($debt, "owedNow after {$step}")
        ->and($summary['debtInRange'])->toBe($debt, "debtInRange after {$step}")
        ->and($summary['totalSpent'])->toBe($billable, "totalSpent after {$step}")
        ->and($summary['orderCount'])->toBe($counted->count(), "orderCount after {$step}");
}

it('keeps owed now equal to the sum of order debts through create, issue, collect, refund, regenerate and cancel', function () {
    $customer = Customer::factory()->create();

    // create: through CreateOrder, as the admin does
    $created = app(CreateOrder::class)([
        'customer_id' => $customer->id,
        'payment_method_id' => (PaymentMethod::query()->first() ?? PaymentMethod::factory()->create())->id,
        'items' => [['product_id' => Product::factory()->create()->id, 'quantity' => 2]],
    ]);
    expect($created->customer_id)->toBe($customer->id);
    assertReportAgreesWithOrders($customer, 'create');

    // a 1000.00 order of 10 units at 100.00 for the rest of the journey
    $order = Invoicing::order([['Ceramic mug', 'MUG-1', 10, '100.00']], null, '0.00', [], $customer);
    assertReportAgreesWithOrders($customer, 'a second order');

    // issue: two invoices, 600.00 and 400.00, nothing collected yet
    $first = Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');
    assertReportAgreesWithOrders($customer, 'issue');

    // collect: the first invoice, through the real action
    app(CollectInvoice::class)($first->fresh(), Collecting::method(), OrderPaymentType::Transfer);
    assertReportAgreesWithOrders($customer, 'collect');

    // refund: two units of the line
    Correcting::refund($order, 2);
    assertReportAgreesWithOrders($customer, 'refund');

    // regenerate: the goods are edited down and the invoices re-issued
    Regenerating::edit($order, '700.00');
    Regenerating::run($order);
    assertReportAgreesWithOrders($customer, 'regenerate');

    // cancel: a third, invoiced but uncollected order (a collected or refunded one cannot be cancelled by hand)
    $third = Invoicing::order([['Ceramic mug', 'MUG-1', 10, '100.00']], null, '0.00', [], $customer);
    Correcting::invoice($third, '400.00');
    assertReportAgreesWithOrders($customer, 'a third invoiced order');

    Correcting::cancel($third);
    assertReportAgreesWithOrders($customer, 'cancel');

});
