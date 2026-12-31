<?php

// Story 0110 (T-21) -- the send action of App\Livewire\Invoices\Index: the confirm guards, the dialog
// and its recipient disclosure, the outcomes and the forged calls. Phase 3 red step: the component, its
// `invoices.index.send.*` lang keys and the dialog do not exist yet. Notifications and the PDF engine are
// faked by BillingList::prepare(); every actor is a non-Super-Admin.

use App\Livewire\Invoices\Index;
use App\Models\InvoiceDelivery;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\InvoicesPanel;
use Tests\Support\Invoices\Invoicing;

beforeEach(function () {
    BillingList::prepare();
});

/**
 * A manager who may view and send invoices (and view orders).
 */
function sendBillingActor(): void
{
    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);
}

test('confirmSendInvoice is a no-op for an unknown id, an id off the current page, a blocked row and a viewer (T-21)', function () {
    $order = Invoicing::thousandOrder();
    $blockedOrder = Invoicing::thousandOrder(['invoice_out_of_date_at' => now()]);
    $blocked = Delivering::invoice($blockedOrder, ['issued_at' => now()->addDay()]);
    $paged = Order::factory()->create();

    for ($i = 0; $i < 25; $i++) {
        BillingList::standard(['issued_at' => now()->addDays(2)->addMinutes($i)], $paged);
    }

    $offPage = Delivering::invoice($order, ['issued_at' => '2020-01-01 00:00:00']);
    sendBillingActor();

    $component = Livewire::test(Index::class)
        ->call('confirmSendInvoice', (string) Str::uuid())
        ->assertSet('pendingInvoiceId', null)
        ->call('confirmSendInvoice', $offPage->id)
        ->assertSet('pendingInvoiceId', null)
        ->call('confirmSendInvoice', $blocked->id)
        ->assertSet('pendingInvoiceId', null);

    expect(BillingList::has($component->html(), 'send-invoice-dialog'))->toBeFalse();

    BillingList::actor(['invoices.view']);
    $viewer = Livewire::test(Index::class)->call('confirmSendInvoice', $blocked->id)->assertSet('pendingInvoiceId', null);
    expect(BillingList::has($viewer->html(), 'send-invoice-dialog'))->toBeFalse()
        ->and(InvoiceDelivery::query()->count())->toBe(0);
});

test('the pending invoice id cannot be set from the client (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    sendBillingActor();

    expect(fn () => Livewire::test(Index::class)->set('pendingInvoiceId', $invoice->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('confirming opens the dialog with the invoice number and the recipient, and cancelSend closes it (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    $email = Delivering::addressOf($invoice);
    sendBillingActor();

    $component = Livewire::test(Index::class);
    expect($component->html())->not->toContain($email);

    $component->call('confirmSendInvoice', $invoice->id)->assertSet('pendingInvoiceId', $invoice->id);
    $html = $component->html();

    expect(BillingList::has($html, 'send-invoice-dialog'))->toBeTrue()
        ->and(BillingList::has($html, 'send-invoice-confirm'))->toBeTrue()
        ->and(BillingList::has($html, 'send-invoice-dismiss'))->toBeTrue()
        ->and($html)->toContain($invoice->number)
        ->and($html)->toContain(e(__('orders.invoice_send.dialog_original', ['email' => $email])))
        ->and($html)->toContain(e(__('orders.invoice_send.dialog_dismiss')));

    $component->call('cancelSend')->assertSet('pendingInvoiceId', null);
    expect($component->html())->not->toContain($email)
        ->and(InvoiceDelivery::query()->count())->toBe(0);
});

test('an invoice already sent opens the dialog with the copy wording (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($invoice, 'sent');
    $email = Delivering::addressOf($invoice);
    sendBillingActor();

    $html = Livewire::test(Index::class)->call('confirmSendInvoice', $invoice->id)->html();

    expect($html)->toContain(e(__('orders.invoice_send.dialog_copy', ['email' => $email])));
});

test('sending an invoice never sent queues the original, toasts it and clears the pending id (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    sendBillingActor();

    $component = Livewire::test(Index::class)
        ->call('confirmSendInvoice', $invoice->id)
        ->call('sendInvoice')
        ->assertSet('pendingInvoiceId', null);

    $delivery = InvoiceDelivery::query()->where('invoice_id', $invoice->id)->sole();
    expect($delivery->is_copy)->toBeFalse()
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('invoices.index.send.sent_original', ['number' => $invoice->number]))
        ->and($component->instance()->rowStates[$invoice->id]['lastDelivery'])->not->toBeNull()
        ->and(Delivering::sentNotifications())->toHaveCount(1);
});

test('sending an invoice already sent queues a copy and toasts the copy wording (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($invoice, 'sent');
    sendBillingActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoice', $invoice->id)->call('sendInvoice');

    $copies = InvoiceDelivery::query()->where('invoice_id', $invoice->id)->where('is_copy', true)->count();
    expect($copies)->toBe(1)
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('invoices.index.send.sent_copy', ['number' => $invoice->number]));
});

test('a refusal after the dialog opened becomes a danger toast and sends nothing (T-21)', function (Closure $change, string $reasonKey) {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    sendBillingActor();
    $component = Livewire::test(Index::class)->call('confirmSendInvoice', $invoice->id)->assertSet('pendingInvoiceId', $invoice->id);

    $change($order->fresh());
    $component->call('sendInvoice')->assertSet('pendingInvoiceId', null);

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__($reasonKey))
        ->and(InvoicesPanel::toast($component, 'success'))->toBeNull()
        ->and(InvoiceDelivery::query()->count())->toBe(0)
        ->and(Delivering::sentNotifications())->toBe([]);
})->with([
    'out of date' => [fn (Order $order) => $order->forceFill(['invoice_out_of_date_at' => now()])->save(), 'invoices.errors.out_of_date'],
    'customer deleted' => [fn (Order $order) => $order->customer->delete(), 'invoices.errors.customer_deleted'],
    'throttled' => [fn (Order $order) => InvoicesPanel::throttle($order), 'invoices.errors.send_throttled'],
]);

test('a forged sendInvoice after losing invoices.send is refused with 403, logged and sends nothing (T-21)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    sendBillingActor();
    $actor = auth()->user();
    $component = Livewire::test(Index::class)->call('confirmSendInvoice', $invoice->id);

    $actor->revokePermissionTo('invoices.send');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Log::spy();

    $component->call('sendInvoice')->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['target_type'] ?? null) === 'invoice')
        ->once();
    expect(InvoiceDelivery::query()->count())->toBe(0)
        ->and(Delivering::sentNotifications())->toBe([]);
});

test('the recipient e-mail is shown only in the open dialog of an invoices.send holder and never in a delivery badge (T-21)', function () {
    $failed = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($failed, 'failed');
    $sent = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($sent, 'sent', true);
    $emails = [Delivering::addressOf($failed), Delivering::addressOf($sent)];

    BillingList::actor(['invoices.view', 'orders.view']);
    $viewer = Livewire::test(Index::class)->call('confirmSendInvoice', $failed->id);
    foreach ($emails as $email) {
        expect($viewer->html())->not->toContain($email);
    }

    sendBillingActor();
    $manager = Livewire::test(Index::class);
    foreach ($emails as $email) {
        expect($manager->html())->not->toContain($email);
    }

    $open = $manager->call('confirmSendInvoice', $failed->id)->html();
    expect($open)->toContain(Delivering::addressOf($failed));
});
