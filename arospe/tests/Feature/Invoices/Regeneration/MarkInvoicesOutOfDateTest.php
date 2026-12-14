<?php

// Story 0108 (T-8, T-29, T-30; U-4, FD-1) -- editing an invoiced order marks it "invoice out of date" instead of issuing anything: the
// first mark keeps its timestamp, only line edits (and resolver totals that changed) set it, and an order without a live standard
// invoice, or a cancelled one, is never marked.

use App\Actions\Invoices\AfterOrderTotalsChanged;
use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\MarkInvoicesOutOfDate;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Actions\Orders\AddOrderItem;
use App\Actions\Orders\RemoveOrderItem;
use App\Actions\Orders\TransitionOrderStatus;
use App\Actions\Orders\UpdateOrderItemQuantity;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Models\Invoice;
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
    $this->actor = Numbering::actingWith('orders.edit', 'orders.refund', 'invoices.collect', 'invoices.create', 'orders.view');
});

/**
 * An invoiced, current order of two lines (600.00 and 400.00) with one live invoice of 600.00.
 */
function invoicedCurrentOrder(): Order
{
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    Correcting::invoice($order, '600.00');

    return $order->fresh();
}

/**
 * Run the hook on the locked order, as a writer inside its transaction does.
 */
function markWith(Order $order, ?bool $invoicedContentChanged = null): void
{
    DB::transaction(function () use ($order, $invoicedContentChanged): void {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

        if ($invoicedContentChanged === null) {
            app(MarkInvoicesOutOfDate::class)($locked);

            return;
        }

        app(AfterOrderTotalsChanged::class)($locked, $invoicedContentChanged);
    });
}

// --- The line actions set the mark (T-8) ------------------------------------------------------------------------------------

test('each line action marks an invoiced order out of date and issues no invoice (T-8)', function (string $action) {
    $order = invoicedCurrentOrder();
    $invoices = Invoice::query()->where('order_id', $order->id)->count();
    $counters = Numbering::snapshot();

    match ($action) {
        'add' => app(AddOrderItem::class)($order, Product::factory()->create(['price' => '10.00', 'stock' => 5])->id, null, 1),
        'remove' => app(RemoveOrderItem::class)($order, Correcting::line($order, 1)->id),
        'quantity' => app(UpdateOrderItemQuantity::class)($order, Correcting::line($order, 1)->id, 3),
    };

    expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull()
        ->and($order->fresh()->isInvoiceOutOfDate())->toBeTrue()
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe($invoices)
        ->and(Numbering::snapshot())->toBe($counters);
})->with(['add', 'remove', 'quantity']);

test('several edits keep the timestamp of the first mark, and an edit that leaves the total unchanged still marks (T-8, FD-1)', function () {
    $order = invoicedCurrentOrder();
    $plate = Correcting::line($order, 1);

    app(UpdateOrderItemQuantity::class)($order->fresh(), $plate->id, 4);

    expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull();

    $first = $order->fresh()->invoice_out_of_date_at;
    $this->travel(10)->minutes();
    app(UpdateOrderItemQuantity::class)($order->fresh(), $plate->id, 3);
    $this->travel(10)->minutes();
    app(UpdateOrderItemQuantity::class)($order->fresh(), $plate->id, 3);

    expect($order->fresh()->invoice_out_of_date_at->equalTo($first))->toBeTrue();

    $unchanged = invoicedCurrentOrder();
    app(UpdateOrderItemQuantity::class)($unchanged->fresh(), Correcting::line($unchanged, 1)->id, 4);

    expect($unchanged->fresh()->total)->toBe('1000.00')
        ->and($unchanged->fresh()->invoice_out_of_date_at)->not->toBeNull();
});

test('an order without a live standard invoice, or a cancelled one, is never marked by a line edit (T-8, T-30)', function (string $state) {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);

    match ($state) {
        'no invoice' => null,
        'only a voided invoice' => Invoice::query()->whereKey(Correcting::invoice($order, '600.00')->id)->toBase()->update(['voided_at' => now()]),
        'only a corrective' => Invoice::factory()->corrective(Invoice::factory()->standard()->forOrder($order)->create(['voided_at' => now()]))->create(),
        'cancelled' => (function () use ($order): void {
            Correcting::invoice($order, '600.00');
            $order->fresh()->forceFill(['status' => OrderStatus::Cancelled])->save();
        })(),
    };

    app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 1)->id);

    expect($order->fresh()->invoice_out_of_date_at)->toBeNull();
})->with(['no invoice', 'only a voided invoice', 'only a corrective', 'cancelled']);

test('one live invoice next to a voided one marks the order (T-30)', function () {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    $voided = Correcting::invoice($order, '200.00');
    Correcting::invoice($order, '300.00');
    Invoice::query()->whereKey($voided->id)->toBase()->update(['voided_at' => now()]);

    app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 1)->id);

    expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
});

// --- The hook (FD-1) ------------------------------------------------------------------------------------------------------

test('the hook marks when told the invoiced content changed, and does not mark when told it did not (FD-1)', function (bool $flag, bool $marked) {
    $order = invoicedCurrentOrder();

    markWith($order, $flag);

    expect($order->fresh()->invoice_out_of_date_at !== null)->toBe($marked);
})->with([
    'content changed' => [true, true],
    'content not changed' => [false, false],
]);

test('the hook defaults to marking: its second parameter is true unless told otherwise (FD-1)', function () {
    $parameter = (new ReflectionMethod(AfterOrderTotalsChanged::class, '__invoke'))->getParameters()[1] ?? null;

    expect($parameter)->not->toBeNull()
        ->and($parameter->isDefaultValueAvailable())->toBeTrue()
        ->and($parameter->getDefaultValue())->toBeTrue();
});

test('marking never clears the mark or moves its timestamp, and sets it only when the order has a live standard invoice (FD-1)', function () {
    $order = invoicedCurrentOrder();

    markWith($order);
    $first = $order->fresh()->invoice_out_of_date_at;
    $this->travel(3)->minutes();
    markWith($order);

    expect($first)->not->toBeNull()
        ->and($order->fresh()->invoice_out_of_date_at->equalTo($first))->toBeTrue();

    $bare = Correcting::order();
    markWith($bare);

    expect($bare->fresh()->invoice_out_of_date_at)->toBeNull();
});

// --- What never marks (T-29) ----------------------------------------------------------------------------------------------

test('refunds, status transitions, customer edits, payment edits and collections never set the mark (T-29)', function (string $change) {
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    $invoice = Correcting::invoice($order, $change === 'status transition' ? null : '600.00', true);

    if ($change !== 'status transition') {
        Correcting::invoice($order, '400.00');
    }

    match ($change) {
        'refund' => Correcting::refund($order, 1, 1),
        'status transition' => app(TransitionOrderStatus::class)($order->fresh(), OrderStatus::Processing),
        'customer edit' => $order->customer->forceFill(['name' => 'Renamed Customer'])->save(),
        'payment edit' => $order->fresh()->forceFill(['payment_method_id' => Collecting::method()->id])->save(),
        'collection' => app(CollectInvoice::class)(Invoice::query()->where('order_id', $order->id)->whereNull('collected_at')->firstOrFail(), Collecting::method(), OrderPaymentType::Card),
        'undo' => app(UndoInvoiceCollection::class)($invoice->fresh()),
    };

    expect($order->fresh()->invoice_out_of_date_at)->toBeNull();
})->with(['refund', 'status transition', 'customer edit', 'payment edit', 'collection', 'undo']);
