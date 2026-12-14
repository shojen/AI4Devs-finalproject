<?php

// Story 0108 (T-15; FD-4, BR-0108-3 as amended) -- the enumeration of what an out-of-date order blocks and allows. Each blocked row names
// the story that owns the guard call; the test fails if an action lacks it. Real actions, a Super Admin caller (so a permission refusal
// can never be mistaken for the guard).

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\IssueInvoice;
use App\Actions\Invoices\SendInvoice;
use App\Actions\Invoices\SendOrderInvoices;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Actions\Orders\CancelOrder;
use App\Actions\Orders\MarkOrderAsPaid;
use App\Actions\Orders\TransitionOrderStatus;
use App\Actions\Orders\UpdateOrderItemQuantity;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $this->actingAs($admin);
});

/**
 * An order of 1000.00 with F1 (600.00, collected) and F2 (200.00, uncollected), marked out of date without changing its total (so
 * there is still room to invoice and nothing but the mark can be the reason of a refusal).
 *
 * @return array{order: Order, collected: Invoice, open: Invoice}
 */
function matrixOrder(): array
{
    $order = Correcting::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
    $collected = Correcting::invoice($order, '600.00', true);
    $open = Correcting::invoice($order, '200.00');
    $order->fresh()->forceFill(['invoice_out_of_date_at' => now()])->save();

    return ['order' => $order->fresh(), 'collected' => $collected, 'open' => $open];
}

/**
 * The blocked rows: [owner story, the action as a closure over the fixture, the error key it refuses on].
 */
dataset('blocked_while_out_of_date', [
    'issue manually, 0101b' => [fn (array $f) => app(IssueInvoice::class)($f['order'], '100.00'), 'invoice', 'invoices.errors.out_of_date'],
    'issue and send (its issuing half), 0101b' => [fn (array $f) => app(IssueInvoice::class)($f['order'], null), 'invoice', 'invoices.errors.out_of_date'],
    'send one invoice, 0104' => [fn (array $f) => app(SendInvoice::class)($f['open']), 'invoice', 'invoices.errors.out_of_date'],
    'send the order\'s invoices, 0104' => [fn (array $f) => app(SendOrderInvoices::class)($f['order']), 'invoice', 'invoices.errors.out_of_date'],
    'collect, 0106' => [fn (array $f) => app(CollectInvoice::class)($f['open'], Collecting::method(), OrderPaymentType::Card), 'invoice', 'invoices.errors.out_of_date'],
    'undo a collection, 0106' => [fn (array $f) => app(UndoInvoiceCollection::class)($f['collected']), 'invoice', 'invoices.errors.out_of_date'],
    'Mark as paid, 0106a' => [fn (array $f) => app(MarkOrderAsPaid::class)($f['order'], Collecting::method(), OrderPaymentType::Card), 'payment_status', 'orders.payment.out_of_date'],
    'refund, 0107' => [fn (array $f) => Correcting::refund($f['order'], 1, 1), 'items', 'invoices.errors.out_of_date'],
]);

test('every blocked action is refused with the out-of-date message on its own error key and changes nothing (T-15)', function (Closure $action, string $key, string $messageKey) {
    $fixture = matrixOrder();
    $world = Correcting::world();

    $errors = Collecting::errors(fn () => $action($fixture));

    expect(array_keys($errors))->toBe([$key])
        ->and((array) $errors[$key])->toBe([__($messageKey)])
        ->and(Correcting::world())->toBe($world);
})->with('blocked_while_out_of_date');

test('viewing and further line edits stay allowed while out of date, and an edit keeps the original mark (T-15)', function () {
    $fixture = matrixOrder();
    $marked = $fixture['order']->invoice_out_of_date_at;
    $this->travel(5)->minutes();

    app(UpdateOrderItemQuantity::class)($fixture['order']->fresh(), Correcting::line($fixture['order'], 1)->id, 3);

    expect(Invoice::query()->whereKey($fixture['collected']->id)->exists())->toBeTrue()
        ->and(auth()->user()->can('view', $fixture['collected']))->toBeTrue()
        ->and($fixture['order']->fresh()->invoice_out_of_date_at->equalTo($marked))->toBeTrue();
});

test('status transitions stay allowed while out of date and leave the mark (T-15)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, null, true);
    $order->fresh()->forceFill(['invoice_out_of_date_at' => now()])->save();

    app(TransitionOrderStatus::class)($order->fresh(), OrderStatus::Processing);

    expect($order->fresh()->status)->toBe(OrderStatus::Processing)
        ->and($order->fresh()->isInvoiceOutOfDate())->toBeTrue();
});

test('a customer edit stays allowed while out of date and leaves the mark (T-15)', function () {
    $fixture = matrixOrder();

    $fixture['order']->customer->forceFill(['name' => 'Renamed Customer'])->save();

    expect($fixture['order']->fresh()->isInvoiceOutOfDate())->toBeTrue();
});

test('cancelling stays allowed while out of date: it voids the live invoices and clears the mark (T-15, U-12)', function () {
    $fixture = matrixOrder();
    Invoice::query()->whereKey($fixture['collected']->id)->toBase()->update(['collected_at' => null, 'collected_by' => null, 'collection_payment_method_id' => null, 'collection_type' => null]);
    $fixture['order']->forceFill(['collected_amount' => '0.00'])->save();

    app(CancelOrder::class)($fixture['order']->fresh());

    expect($fixture['order']->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($fixture['order']->fresh()->invoice_out_of_date_at)->toBeNull()
        ->and(Correcting::correctives($fixture['order']))->toHaveCount(2);
});

test('regenerating stays allowed while out of date and clears the mark (T-15)', function () {
    $fixture = matrixOrder();
    Numbering::actingWith('invoices.create', 'invoices.collect');

    Regenerating::run($fixture['order']);

    expect($fixture['order']->fresh()->invoice_out_of_date_at)->toBeNull();
});

test('once regenerated, every blocked action works again (T-15)', function () {
    $fixture = matrixOrder();
    Regenerating::run($fixture['order']);
    $open = Regenerating::live($fixture['order'])->first(fn (Invoice $invoice): bool => ! $invoice->isCollected());

    $collected = app(CollectInvoice::class)($open, Collecting::method(), OrderPaymentType::Card);

    expect($collected->isCollected())->toBeTrue();
});
