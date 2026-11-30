<?php

// Story 0106a (T-9b, T-9c, FD-10, FD-13, FD-15) -- the order detail after the shortcut: the confirm dialog shows what is
// still owed (`debt()`, never the order total) and says when an invoice will be issued; the payment line reads the latest
// collection of the order's invoices and falls back to the legacy `order_payments` row.
// Probes are by data-test hook (`payment-info`, `mark-as-paid`), never by badge markup.

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Orders\Show;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\OrdersUi;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

function showDialogActor(string $locale = 'en'): User
{
    $actor = MarkAsPaidUi::actor(['orders.view', 'orders.edit', 'invoices.collect', 'invoices.create'], $locale);
    test()->actingAs($actor);

    return $actor;
}

/**
 * 1000.00 order with a collected 600.00 invoice and 400.00 not yet invoiced (the story's dialog scenario).
 */
function showDialogPartlyCollected(): Order
{
    $order = Invoicing::thousandOrder(['order_number' => 'ORD-DLG-400']);
    Collecting::invoice($order, '600.00', true);
    Collecting::sync($order);

    return $order->fresh();
}

function showDialogHtml(Order $order): string
{
    return MarkAsPaidUi::dialog(Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid')->html());
}

// T-9c
test('the dialog shows the 400.00 still owed under the amount-due label, says an invoice will be issued first and uses the collect body (T-9c)', function () {
    showDialogActor();
    $order = showDialogPartlyCollected();

    $dialog = showDialogHtml($order);

    expect($dialog)->toContain(e(__('orders.payment.dialog_amount_due')))
        ->toContain('€ 400.00')
        ->toContain(e(__('orders.payment.dialog_issue_notice')))
        ->toContain(e(__('orders.payment.dialog_body_collect', ['number' => 'ORD-DLG-400'])))
        ->not->toContain('Amount received')
        ->not->toContain('1000.00')
        ->not->toContain('1,000.00');
});

test('a fully invoiced order with 400.00 uncollected shows that debt and no issue notice (T-9c)', function () {
    showDialogActor();
    $order = Shortcut::situation(4);

    $dialog = showDialogHtml($order);

    expect($dialog)->toContain(e(__('orders.payment.dialog_amount_due')))
        ->toContain('€ 400.00')
        ->toContain(e(__('orders.payment.dialog_body_collect', ['number' => $order->order_number])))
        ->not->toContain(e(__('orders.payment.dialog_issue_notice')));
});

test('the amount shown is debt(), never the total: a pending order with 100.00 refunded shows 900.00 and the issue notice (T-9c)', function () {
    showDialogActor();
    $order = Shortcut::situation(10);

    $dialog = showDialogHtml($order);

    expect($order->debt())->toBe('900.00')
        ->and($dialog)->toContain('€ 900.00')
        ->not->toContain('1000.00')
        ->toContain(e(__('orders.payment.dialog_issue_notice')));
});

test('a Spanish administrator gets the amount-due label, the collect body and the issue notice in Spanish (T-9c)', function () {
    $actor = showDialogActor('es');
    app()->setLocale($actor->ui_locale);
    $order = showDialogPartlyCollected();

    $dialog = showDialogHtml($order);

    expect($dialog)->toContain('Importe pendiente')
        ->toContain('Esto marca como cobradas por transferencia bancaria todas las facturas pendientes de cobro del pedido ORD-DLG-400. No se puede deshacer desde aquí.')
        ->toContain('Primero se emitirá una factura por el importe aún no facturado.')
        ->not->toContain('Importe recibido');
});

test('closing and reopening the dialog never reads the amount from client input: the server renders it from the order (T-9c, FD-13)', function () {
    showDialogActor();
    $order = showDialogPartlyCollected();

    $component = Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid');
    Order::query()->whereKey($order->id)->update(['collected_amount' => '700.00']);
    $component->call('dismissMarkAsPaid')->call('confirmMarkAsPaid');

    expect(MarkAsPaidUi::dialog($component->html()))->toContain('€ 300.00');
});

// T-9b
test('after a shortcut the payment line shows the latest collection with who collected it and when (T-9b)', function () {
    $actor = showDialogActor();
    $order = Shortcut::situation(1);

    $component = Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid')->call('markAsPaid');

    expect(MarkAsPaidUi::text($component->html(), 'payment-info'))->toBe('Paid on 15/06/2026 10:00 (Bank transfer), recorded by '.$actor->name);
});

test('the payment line follows the latest collection when several invoices were collected at different moments (T-9b)', function () {
    showDialogActor();
    $first = User::factory()->create(['name' => 'Early Collector']);
    $second = User::factory()->create(['name' => 'Late Collector']);
    $order = Invoicing::thousandOrder(['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);
    Collecting::invoice($order, '600.00', true, ['collected_at' => '2026-03-01 09:00:00', 'collected_by' => $first->id]);
    Collecting::invoice($order, '400.00', true, ['collected_at' => '2026-04-02 17:45:00', 'collected_by' => $second->id]);

    $html = Livewire::test(Show::class, ['order' => $order->fresh()])->html();

    expect(MarkAsPaidUi::text($html, 'payment-info'))->toBe('Paid on 02/04/2026 17:45 (Bank transfer), recorded by Late Collector');
});

test('a partially paid order shows the last-collection copy, with and without the collector (T-9b)', function () {
    showDialogActor();
    $collector = User::factory()->create(['name' => 'Olga Pérez']);
    $order = Shortcut::situation(4);
    Invoice::query()->where('order_id', $order->id)->whereNotNull('collected_at')->toBase()->update(['collected_by' => $collector->id, 'collected_at' => '2026-03-04 14:05:00']);

    $withCollector = MarkAsPaidUi::text(Livewire::test(Show::class, ['order' => $order->fresh()])->html(), 'payment-info');
    Invoice::query()->where('order_id', $order->id)->whereNotNull('collected_at')->toBase()->update(['collected_by' => null]);
    $without = MarkAsPaidUi::text(Livewire::test(Show::class, ['order' => $order->fresh()])->html(), 'payment-info');

    expect($withCollector)->toBe('Last collection on 04/03/2026 14:05 (Bank transfer), recorded by Olga Pérez')
        ->and($without)->toBe('Last collection on 04/03/2026 14:05 (Bank transfer)');
});

test('a situation-10 order after the shortcut (refund state) shows the paid-on line, not the partial copy (T-9b)', function () {
    $actor = showDialogActor();
    $order = Shortcut::situation(10);

    $component = Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid')->call('markAsPaid');

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(MarkAsPaidUi::text($component->html(), 'payment-info'))->toBe('Paid on 15/06/2026 10:00 (Bank transfer), recorded by '.$actor->name);
});

test('an old paid order with only a legacy order_payments row still shows its payment line (T-9b, FD-10)', function () {
    showDialogActor();
    $recorder = User::factory()->create(['name' => 'Legacy Recorder']);
    $order = Order::factory()->withItems(1)->create(['status' => OrderStatus::Processing, 'payment_status' => PaymentStatus::Paid]);
    OrderPayment::factory()->create(['order_id' => $order->id, 'paid_at' => '2026-01-02 09:30:00', 'recorded_by' => $recorder->id]);

    expect(MarkAsPaidUi::text(Livewire::test(Show::class, ['order' => $order])->html(), 'payment-info'))
        ->toBe('Paid on 02/01/2026 09:30 (Bank transfer), recorded by Legacy Recorder');
});

test('an order with neither a collected invoice nor a legacy payment shows no payment line (T-9b)', function () {
    showDialogActor();
    $order = Shortcut::situation(3);

    expect(OrdersUi::present(Livewire::test(Show::class, ['order' => $order])->html(), 'payment-info'))->toBeFalse();
});

test('a carried-over collection with a null collection_type renders the detail page and its payment line with the payment method label (S-1)', function () {
    showDialogActor();
    $order = Invoicing::thousandOrder(['payment_status' => PaymentStatus::Paid, 'collected_amount' => '1000.00']);
    $invoice = Collecting::invoice($order, '1000.00', true, ['collection_carried_over' => true, 'collected_by' => null, 'collected_at' => '2026-02-03 11:15:00']);
    DB::table('invoices')->where('id', $invoice->id)->update(['collection_type' => null]);

    $html = Livewire::test(Show::class, ['order' => $order->fresh()])->assertOk()->html();

    expect(MarkAsPaidUi::text($html, 'payment-info'))->toBe('Paid on 03/02/2026 11:15 (Bank transfer)');
});
