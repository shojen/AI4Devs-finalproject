<?php

// Story 0106a (T-9, T-9e, FD-8) -- the two stored-column predicates the button visibility and the action share:
// Order::canMarkAsPaid() (the state part) and Order::needsInvoiceToMarkAsPaid() (reads a pre-loaded aggregate of the
// order's invoice totals, never a query of its own).

use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Orders\Show;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

// T-9
test('canMarkAsPaid is true for situations 1-4 and 10 and false for 5-9, from stored columns only (T-9)', function (int $situation, bool $canMark) {
    $order = Shortcut::situation($situation);
    $queries = Shortcut::statements(function () use ($order, $canMark): void {
        expect($order->canMarkAsPaid())->toBe($canMark);
    });

    expect($queries)->toBe([]);
})->with('mark_as_paid_situations');

test('needsInvoiceToMarkAsPaid matches the literal expectation and ComputeOrderInvoiceBalance\'s uninvoiced > 0 over the whole dataset, and runs no query (T-9)', function (int $situation, bool $canMark, bool $needsInvoice) {
    $order = Shortcut::situation($situation)->loadSum('invoices', 'total');
    $uninvoiced = app(ComputeOrderInvoiceBalance::class)($order)['uninvoiced'];

    $queries = Shortcut::statements(function () use ($order, $needsInvoice): void {
        expect($order->needsInvoiceToMarkAsPaid())->toBe($needsInvoice);
    });

    expect($needsInvoice)->toBe(bccomp($uninvoiced, '0.00', 2) > 0)
        ->and($queries)->toBe([]);
})->with('mark_as_paid_situations');

test('a partially paid order whose debt is 0.00 cannot be marked as paid (T-9)', function () {
    $order = Invoicing::thousandOrder(['payment_status' => PaymentStatus::PartiallyPaid, 'collected_amount' => '1000.00'])->fresh();

    expect($order->debt())->toBe('0.00')
        ->and($order->canMarkAsPaid())->toBeFalse();
});

test('a partially paid order with debt can be marked as paid (T-9)', function () {
    $order = Invoicing::thousandOrder(['payment_status' => PaymentStatus::PartiallyPaid, 'collected_amount' => '600.00'])->fresh();

    expect($order->debt())->toBe('400.00')
        ->and($order->canMarkAsPaid())->toBeTrue();
});

test('an out-of-date order, a cancelled one and a stored refund state cannot be marked as paid even with debt (T-9, FD-8)', function (array $overrides) {
    $order = Invoicing::thousandOrder($overrides)->fresh();

    expect($order->canMarkAsPaid())->toBeFalse();
})->with([
    'out of date' => [['invoice_out_of_date_at' => now()]],
    'cancelled' => [['status' => OrderStatus::Cancelled]],
    'partially refunded' => [['payment_status' => PaymentStatus::PartiallyRefunded, 'refunded_amount' => '100.00']],
    'paid' => [['payment_status' => PaymentStatus::Paid]],
]);

test('canMarkAsPaid does not require refunded_amount to be 0.00: a pending order with refunds recorded is offered (T-9, Q-P2-5 (b))', function () {
    expect(Invoicing::thousandOrder(['refunded_amount' => '100.00'])->fresh()->canMarkAsPaid())->toBeTrue();
});

test('a pending order with a zero total owes nothing and cannot be marked as paid (T-9)', function () {
    expect(Collecting::order('0.00')->canMarkAsPaid())->toBeFalse();
});

// T-9e
test('an order with no invoices and a loaded aggregate reads 0.00 invoiced: it needs an invoice when billable is above zero, not when it is zero (N-5, T-9e)', function () {
    $billable = Invoicing::thousandOrder()->fresh()->loadSum('invoices', 'total');
    $nothing = Collecting::order('0.00')->loadSum('invoices', 'total');

    expect($billable->invoices_sum_total)->toBeNull()
        ->and($billable->needsInvoiceToMarkAsPaid())->toBeTrue()
        ->and($nothing->needsInvoiceToMarkAsPaid())->toBeFalse();
});

test('an order without the aggregate loaded throws a LogicException instead of silently defaulting (N-5, T-9e)', function () {
    $order = Order::query()->findOrFail(Invoicing::thousandOrder()->id);

    expect(fn () => $order->needsInvoiceToMarkAsPaid())->toThrow(LogicException::class);
});

test('the action called with a bare Order::query()->find() succeeds in situations 3 and 4 for edit + collect, because it loads the aggregate itself (N-5, T-9e)', function (int $situation) {
    Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation($situation);

    Shortcut::run(Order::query()->find($order->id));

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
})->with([3, 4]);

test('the order detail re-renders after a successful mark without throwing, the predicate being evaluated on a reloaded order (N-5, T-9e)', function () {
    Shortcut::actor('orders.view', 'orders.edit', 'invoices.collect', 'invoices.create');
    $order = Shortcut::situation(1);

    $component = Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid')->call('markAsPaid');

    $component->assertOk()->assertHasNoErrors();
    expect($component->instance()->canMarkPaid)->toBeFalse()
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('OrderFactory::paidViaInvoice builds a paid order whose money lives on one collected invoice, with no legacy payment row (class contract)', function () {
    $order = Order::factory()->paidViaInvoice()->create(['subtotal' => '80.00', 'total' => '80.00'])->fresh();
    $invoice = $order->invoices()->sole();

    expect($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->collected_amount)->toBe('80.00')
        ->and($order->debt())->toBe('0.00')
        ->and($invoice->total)->toBe('80.00')
        ->and($invoice->collected_at)->not->toBeNull()
        ->and($order->payment()->exists())->toBeFalse();
});
