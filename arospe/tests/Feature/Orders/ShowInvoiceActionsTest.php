<?php

// Story 0109b (T-5..T-10) -- the write side of the invoices panel on App\Livewire\Orders\Show: per-invoice
// send, order-level send, collect, undo, the per-ability gating and the locked/scoped ids. Phase 3 red step:
// confirmSendInvoice, sendInvoice, confirmSendOrderInvoices, sendOrderInvoices, openCollectModal,
// collectInvoice, confirmUndoCollection, undoCollection, the dismissers, the pending/collect state and the
// panel hooks do not exist yet.
//
// Every actor is a non-Super-Admin (InvoicesPanel::actor). A forced write needs a pending id, which only an
// opener sets, so "forced" 403 tests open the dialog as a holder and revoke the permission afterwards (as the
// 0109a list tests do); the order-level send has no pending id and is forced directly.

use App\Actions\Invoices\CollectInvoice;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\InvoicesPanel;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\OrdersUi;

const ACTIONS_SENDER = ['invoices.view', 'invoices.send', 'invoices.create'];
const ACTIONS_COLLECTOR = ['invoices.view', 'invoices.collect'];

beforeEach(function () {
    Delivering::prepare();
});

// ---------------------------------------------------------------------------------------------
// T-5 -- per-invoice send
// ---------------------------------------------------------------------------------------------

test('confirming the send of an invoice never sent queues one original, closes the dialog and toasts (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    $email = $order->customer->email;
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendInvoice', $invoice->id);

    $component->assertSet('showInvoiceSendConfirm', true)
        ->assertSet('pendingInvoiceId', $invoice->id)
        ->assertSet('pendingInvoiceAction', 'send');

    $dialog = $component->html();
    expect($dialog)->toContain('data-test="send-invoice-dialog"')
        ->and($dialog)->toContain($invoice->number)
        ->and($dialog)->toContain(e(__('orders.invoice_send.dialog_original', ['email' => $email])));

    $component->call('sendInvoice');

    $delivery = InvoiceDelivery::query()->sole();

    expect($delivery->invoice_id)->toBe($invoice->id)
        ->and($delivery->is_copy)->toBeFalse()
        ->and($delivery->recipient_email)->toBe($email)
        ->and(InvoicesPanel::toast($component, 'success'))->toContain($invoice->number);
    $component->assertSet('showInvoiceSendConfirm', false)->assertSet('pendingInvoiceId', null)->assertSet('pendingInvoiceAction', '');
});

test('confirming the resend of an invoice already sent queues a copy and the dialog says so (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    Delivering::deliver($invoice, 'sent');
    $email = $order->customer->email;
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendInvoice', $invoice->id);

    expect($component->html())->toContain(e(__('orders.invoice_send.dialog_copy', ['email' => $email])));

    $component->call('sendInvoice');

    expect(InvoiceDelivery::query()->count())->toBe(2)
        ->and(InvoiceDelivery::query()->latest('id')->first()->is_copy)->toBeTrue();
});

test('the send button label follows the last delivery: Send when none or failed, Resend (copy) otherwise (T-5)', function (?string $status, string $labelKey) {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);

    if ($status !== null) {
        Delivering::deliver($invoice, $status);
    }

    InvoicesPanel::actor(ACTIONS_SENDER);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::enabled($html, 'send-invoice-'.$invoice->id))->toBeTrue()
        ->and(InvoicesPanel::buttonText($html, 'send-invoice-'.$invoice->id))->toBe(__($labelKey));
})->with([
    'never sent' => [null, 'invoices.panel.send'],
    'failed' => ['failed', 'invoices.panel.send'],
    'queued' => ['queued', 'invoices.panel.resend'],
    'sent' => ['sent', 'invoices.panel.resend'],
]);

test('a voided standard invoice has its send button disabled with the action reason, and the opener opens nothing (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $voided = Delivering::invoice($order, ['voided_at' => now()]);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order);
    $reasonKey = InvoicesPanel::rowOf($component, $voided)['sendReasonKey'];
    $row = InvoicesPanel::row($component->html(), $voided->id);

    expect($reasonKey)->toBe('invoices.errors.nothing_to_send')
        ->and(OrdersUi::disabled($row, 'send-invoice-'.$voided->id))->toBeTrue()
        ->and($row)->toContain(e(__($reasonKey)))
        ->and($row)->not->toContain($reasonKey);

    $component->call('confirmSendInvoice', $voided->id)->assertSet('showInvoiceSendConfirm', false)->assertSet('pendingInvoiceId', null);
});

test('a corrective is sendable from the panel (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $standard = Delivering::invoice($order);
    $corrective = Delivering::corrective($standard);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order);

    expect(OrdersUi::enabled($component->html(), 'send-invoice-'.$corrective->id))->toBeTrue();

    $component->call('confirmSendInvoice', $corrective->id)->call('sendInvoice');

    expect(InvoiceDelivery::query()->where('invoice_id', $corrective->id)->count())->toBe(1);
});

test('a state that turns bad after the invoice dialog opened is refused with a danger toast, closes the dialog and sends nothing (T-5)', function (Closure $spoil, string $messageKey) {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendInvoice', $invoice->id);
    $component->assertSet('showInvoiceSendConfirm', true);

    $spoil($order);

    $component->call('sendInvoice');

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__($messageKey))
        ->and(InvoiceDelivery::query()->count())->toBe(0);
    $component->assertSet('showInvoiceSendConfirm', false)->assertSet('pendingInvoiceId', null);
})->with([
    'soft-deleted customer' => [fn (Order $order) => $order->customer->delete(), 'invoices.errors.customer_deleted'],
    'unusable e-mail' => [fn (Order $order) => $order->customer->forceFill(['email' => 'not-an-address'])->save(), 'invoices.errors.customer_email_unusable'],
    'out of date' => [fn (Order $order) => $order->forceFill(['invoice_out_of_date_at' => now()])->save(), 'invoices.errors.out_of_date'],
]);

test('dismissing the invoice send dialog closes it, clears the pending invoice and sends nothing (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendInvoice', $invoice->id);

    expect($component->html())->toContain('data-test="send-invoice-dismiss"')->toContain('data-test="send-invoice-confirm"');

    $component->call('dismissInvoiceDialog')->assertSet('showInvoiceSendConfirm', false)->assertSet('pendingInvoiceId', null);

    expect(InvoiceDelivery::query()->count())->toBe(0);
});

test('calling sendInvoice twice after one confirm sends one original, the second call being a silent no-op (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    InvoicesPanel::open($order)->call('confirmSendInvoice', $invoice->id)->call('sendInvoice')->call('sendInvoice');

    expect(InvoiceDelivery::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------
// T-6 -- order-level send
// ---------------------------------------------------------------------------------------------

test('the order-level send button shows the list modes and reasons (T-6)', function (Closure $arrange, array $permissions, ?string $labelKey, ?string $reasonKey) {
    $order = $arrange();
    InvoicesPanel::actor($permissions);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::present($html, 'send-order-invoices'))->toBeTrue();

    if ($labelKey !== null) {
        expect(OrdersUi::enabled($html, 'send-order-invoices'))->toBeTrue()
            ->and(InvoicesPanel::buttonText($html, 'send-order-invoices'))->toBe(__('orders.invoice_send.'.$labelKey));
    } else {
        expect(OrdersUi::disabled($html, 'send-order-invoices'))->toBeTrue()
            ->and($html)->toContain(e(__($reasonKey)))
            ->and($html)->not->toContain($reasonKey);
    }
})->with([
    'no invoice' => [fn (): Order => Invoicing::thousandOrder(), ACTIONS_SENDER, 'issue_and_send', null],
    'invoice never sent' => [function (): Order {
        $order = Invoicing::thousandOrder();
        Delivering::invoice($order);

        return $order;
    }, ACTIONS_SENDER, 'send', null],
    'invoice already sent' => [function (): Order {
        $order = Invoicing::thousandOrder();
        Delivering::deliver(Delivering::invoice($order), 'sent');

        return $order;
    }, ACTIONS_SENDER, 'resend', null],
    'no invoice, without invoices.create' => [fn (): Order => Invoicing::thousandOrder(), ['invoices.view', 'invoices.send'], null, 'orders.invoice_send.needs_create'],
    'out of date' => [function (): Order {
        $order = Invoicing::thousandOrder(['invoice_out_of_date_at' => now()]);
        Delivering::invoice($order);

        return $order;
    }, ACTIONS_SENDER, null, 'invoices.errors.out_of_date'],
    'throttled' => [function (): Order {
        $order = Invoicing::thousandOrder();
        Delivering::invoice($order);
        InvoicesPanel::throttle($order);

        return $order;
    }, ACTIONS_SENDER, null, 'invoices.errors.send_throttled'],
    'nothing to send' => [fn (): Order => Invoicing::order(lines: []), ACTIONS_SENDER, null, 'invoices.errors.nothing_to_send'],
]);

test('a viewer without invoices.send gets no order-level send button (T-6, T-9)', function () {
    $order = Invoicing::thousandOrder();
    Delivering::invoice($order);
    InvoicesPanel::actor(['invoices.view', 'invoices.collect']);

    expect(InvoicesPanel::open($order)->html())->not->toContain('data-test="send-order-invoices"');
});

test('"Issue and send" from the panel issues one invoice for the whole uninvoiced amount and sends the original (T-6)', function () {
    $order = Invoicing::thousandOrder();
    $email = $order->customer->email;
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendOrderInvoices');

    $component->assertSet('showOrderSendConfirm', true);
    $dialog = $component->html();
    expect($dialog)->toContain('data-test="order-send-dialog"')
        ->and($dialog)->toContain('data-test="order-send-confirm"')
        ->and($dialog)->toContain('data-test="order-send-dismiss"')
        ->and($dialog)->toContain(e(__('orders.invoice_send.dialog_title', ['number' => $order->order_number])))
        ->and($dialog)->toContain(e(__('orders.invoice_send.dialog_issue', ['amount' => '€ 1000.00', 'email' => $email])));

    $component->call('sendOrderInvoices');

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $delivery = InvoiceDelivery::query()->sole();

    expect($invoice->total)->toBe('1000.00')
        ->and($delivery->invoice_id)->toBe($invoice->id)
        ->and($delivery->is_copy)->toBeFalse()
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]));
    $component->assertSet('showOrderSendConfirm', false);
});

test('the order-level send of an unsent invoice queues the original and of a sent one a copy, with the matching dialog text (T-6)', function (bool $alreadySent) {
    $order = Invoicing::thousandOrder();
    $invoice = Delivering::invoice($order);
    $email = $order->customer->email;

    if ($alreadySent) {
        Delivering::deliver($invoice, 'sent');
    }

    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendOrderInvoices');

    expect($component->html())->toContain(e(__($alreadySent ? 'orders.invoice_send.dialog_copy' : 'orders.invoice_send.dialog_original', ['email' => $email])));

    $component->call('sendOrderInvoices');

    expect(InvoiceDelivery::query()->latest('id')->first()->is_copy)->toBe($alreadySent)
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]));
})->with([
    'original' => [false],
    'copy' => [true],
]);

test('the order-level dialog prints the attachment count from the describer when more than one invoice goes out (T-6)', function () {
    $order = Invoicing::thousandOrder();
    Delivering::invoice($order);
    Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order);
    $count = InvoicesPanel::invoicing($component)['send']['attachmentCount'];
    $dialog = $component->call('confirmSendOrderInvoices')->html();

    expect($count)->toBeGreaterThan(1)
        ->and($dialog)->toContain(e(__('orders.invoice_send.dialog_count', ['count' => $count])));
});

test('an invoice issued but not queued is reported with a warning toast, exists, and the panel then offers Send (T-6)', function () {
    $order = Invoicing::thousandOrder();
    InvoicesPanel::actor(ACTIONS_SENDER);
    $armed = false;

    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($query->sql), 'insert into `invoice_deliveries`')) {
            throw new RuntimeException('delivery recording failed');
        }
    });

    $component = InvoicesPanel::open($order)->call('confirmSendOrderInvoices');

    $armed = true;
    $component->call('sendOrderInvoices');
    $armed = false;

    expect(InvoicesPanel::toast($component, 'warning'))->toBe(__('orders.invoice_send.issued_not_queued'))
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(InvoiceDelivery::query()->count())->toBe(0);
    $component->assertSet('showOrderSendConfirm', false);
    expect(InvoicesPanel::buttonText($component->html(), 'send-order-invoices'))->toBe(__('orders.invoice_send.send'));
});

test('a forced order-level send while the order is throttled toasts the throttle message, closes the dialog and sends nothing (T-6)', function () {
    $order = Invoicing::thousandOrder();
    Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    $component = InvoicesPanel::open($order)->call('confirmSendOrderInvoices');
    $component->assertSet('showOrderSendConfirm', true);

    InvoicesPanel::throttle($order);
    $component->call('sendOrderInvoices');

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__('invoices.errors.send_throttled'))
        ->and(InvoiceDelivery::query()->count())->toBe(0);
    $component->assertSet('showOrderSendConfirm', false);
});

test('the order-level opener opens nothing when the describer says the send is blocked, and dismissing closes the dialog (T-6)', function () {
    $order = Invoicing::thousandOrder(['invoice_out_of_date_at' => now()]);
    Delivering::invoice($order);
    InvoicesPanel::actor(ACTIONS_SENDER);

    InvoicesPanel::open($order)->call('confirmSendOrderInvoices')->assertSet('showOrderSendConfirm', false);

    $fresh = Invoicing::thousandOrder();
    Delivering::invoice($fresh);

    InvoicesPanel::open($fresh)->call('confirmSendOrderInvoices')->assertSet('showOrderSendConfirm', true)
        ->call('dismissInvoiceDialog')->assertSet('showOrderSendConfirm', false);

    expect(InvoiceDelivery::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------
// T-7 -- collect
// ---------------------------------------------------------------------------------------------

test('opening the collect modal preselects the first method and its default type, and renders every hook (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    $method = InvoicesPanel::method();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);

    $component->assertSet('showCollectModal', true)
        ->assertSet('pendingInvoiceId', $open->id)
        ->assertSet('pendingInvoiceAction', 'collect')
        ->assertSet('collectPaymentMethodId', $method->id)
        ->assertSet('collectType', OrderPaymentType::Transfer->value);

    $html = $component->html();

    foreach (['collect-invoice-modal', 'collect-method', 'collect-type', 'collect-submit', 'collect-dismiss'] as $hook) {
        expect($html)->toContain('data-test="'.$hook.'"');
    }

    expect($html)->toContain(e(__('invoices.collect.title', ['number' => $open->number])))
        ->and($html)->toContain(e($method->code->label()));
});

test('a valid method and type collect the invoice, refresh the debt and status and close the modal with a success toast (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    $method = InvoicesPanel::method();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);

    expect($component->html())->toContain('data-test="order-debt"');

    $component->set('collectType', OrderPaymentType::Card->value)->call('collectInvoice');

    $collected = $open->fresh();
    $html = $component->html();

    expect($collected->isCollected())->toBeTrue()
        ->and($collected->collection_type)->toBe(OrderPaymentType::Card->value)
        ->and($collected->collection_payment_method_id)->toBe($method->id)
        ->and($order->fresh()->debt())->toBe('0.00')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($html)->not->toContain('data-test="order-debt"')
        ->and(InvoicesPanel::row($html, $open->id))->toContain(e(__('invoices.badges.collected')))
        ->and(InvoicesPanel::toast($component, 'success'))->toStartWith(Str::before(__('invoices.collect.done'), ':debt'))
        ->and(InvoicesPanel::toast($component, 'success'))->toContain('0.00')
        ->and(InvoicesPanel::toast($component, 'success'))->toContain(__('orders.payment_statuses.paid'));
    $component->assertSet('showCollectModal', false)->assertSet('pendingInvoiceId', null)->assertSet('collectError', null);
});

test('a forged collect type is refused on the property and nothing is written (T-7)', function (string $forged) {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id)->set('collectType', $forged)->call('collectInvoice');

    $component->assertHasErrors('collectType')->assertSet('showCollectModal', true);
    expect($open->fresh()->isCollected())->toBeFalse();
})->with(['x', '', 'TRANSFER', 'cash']);

test('an unknown or empty payment method id is refused on the property and nothing is written (T-7)', function (string $forged) {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id)->set('collectPaymentMethodId', $forged)->call('collectInvoice');

    $component->assertHasErrors('collectPaymentMethodId')->assertSet('showCollectModal', true);
    expect($open->fresh()->isCollected())->toBeFalse();
})->with([
    'unknown uuid' => [(string) Str::uuid()],
    'garbage' => ['not-an-id'],
    'empty' => [''],
]);

test('an action refusal is shown inside the collect dialog, which stays open, and the invoice keeps its first collection (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);
    app(CollectInvoice::class)($open->fresh(), InvoicesPanel::method(), OrderPaymentType::Paypal);

    $component->call('collectInvoice');

    $component->assertSet('collectError', __('invoices.errors.already_collected'))->assertSet('showCollectModal', true);
    expect($component->html())->toContain('data-test="collect-error"')->toContain(e(__('invoices.errors.already_collected')))
        ->and($open->fresh()->collection_type)->toBe(OrderPaymentType::Paypal->value);
});

test('a payment method deleted while the modal is open is refused with payment_method_missing inside the dialog and nothing is written (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    $method = InvoicesPanel::method();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);
    $fired = 0;

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);

    Gate::after(function ($user, string $ability, $result, array $arguments) use ($method, &$fired): void {
        if ($ability === 'collect' && ($arguments[0] ?? null) instanceof Invoice && $fired === 0) {
            $fired++;
            Schema::disableForeignKeyConstraints();
            DB::table('payment_methods')->where('id', $method->id)->delete();
            Schema::enableForeignKeyConstraints();
        }
    });

    $component->call('collectInvoice');

    expect($fired)->toBe(1)
        ->and(PaymentMethod::query()->count())->toBe(0)
        ->and($open->fresh()->isCollected())->toBeFalse();
    $component->assertSet('collectError', __('invoices.errors.payment_method_missing'))->assertSet('showCollectModal', true);
});

test('changing the method reselects its default type, and an unknown id leaves the type alone (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    $method = InvoicesPanel::method();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id)
        ->set('collectType', OrderPaymentType::Card->value)
        ->set('collectPaymentMethodId', (string) Str::uuid())
        ->assertSet('collectType', OrderPaymentType::Card->value)
        ->set('collectPaymentMethodId', $method->id)
        ->assertSet('collectType', OrderPaymentType::Transfer->value);

    expect($component->html())->toContain('data-test="collect-type"');
});

test('dismissing the collect modal clears the pending invoice, the selection and the error without writing (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id)->call('closeCollectModal');

    $component->assertSet('showCollectModal', false)->assertSet('pendingInvoiceId', null)->assertSet('pendingInvoiceAction', '')->assertSet('collectError', null);
    expect($open->fresh()->isCollected())->toBeFalse();
});

test('calling collectInvoice twice after one confirm collects once and the second call is a silent no-op (T-7)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id)->call('collectInvoice')->call('collectInvoice');

    $component->assertSet('collectError', null);
    expect($order->fresh()->debt())->toBe('0.00');
});

// ---------------------------------------------------------------------------------------------
// T-8 -- undo
// ---------------------------------------------------------------------------------------------

test('undoing a collection reverses it, grows the debt and toasts (T-8)', function () {
    [$order, $collected] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('confirmUndoCollection', $collected->id);

    $component->assertSet('showUndoDialog', true)->assertSet('pendingInvoiceId', $collected->id)->assertSet('pendingInvoiceAction', 'undo');
    expect($component->html())->toContain('data-test="confirm-dialog-undo-collection"')
        ->toContain('data-test="confirm-dialog-undo-collection-confirm"')
        ->toContain('data-test="confirm-dialog-undo-collection-dismiss"')
        ->toContain(e(__('invoices.undo.title', ['number' => $collected->number])));

    $component->call('undoCollection');

    $html = $component->html();

    expect($collected->fresh()->isCollected())->toBeFalse()
        ->and($order->fresh()->debt())->toBe('1000.00')
        ->and(InvoicesPanel::row($html, $collected->id))->toContain(e(__('invoices.badges.not_collected')))
        ->and($html)->toContain('data-test="order-debt"')
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('invoices.undo.done'));
    $component->assertSet('showUndoDialog', false)->assertSet('pendingInvoiceId', null);
});

test('after a refund the undo button is disabled with the reason and the opener opens nothing (T-8)', function () {
    $order = Collecting::order('1000.00', ['refunded_amount' => '100.00', 'payment_status' => PaymentStatus::PartiallyRefunded]);
    $collected = Collecting::invoice($order, '600.00', true);
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order);
    $row = InvoicesPanel::row($component->html(), $collected->id);

    expect(OrdersUi::disabled($row, 'undo-invoice-'.$collected->id))->toBeTrue()
        ->and($row)->toContain(e(__('invoices.errors.undo_has_refund')))
        ->and($row)->not->toContain('invoices.errors.undo_has_refund');

    $component->call('confirmUndoCollection', $collected->id)->assertSet('showUndoDialog', false)->assertSet('pendingInvoiceId', null);
});

test('a refund recorded after the undo dialog opened is refused with the action message, closes the dialog and keeps the collection (T-8)', function () {
    [$order, $collected] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('confirmUndoCollection', $collected->id);
    $component->assertSet('showUndoDialog', true);

    $order->forceFill(['refunded_amount' => '100.00'])->save();

    $component->call('undoCollection');

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__('invoices.errors.undo_has_refund'))
        ->and($collected->fresh()->isCollected())->toBeTrue();
    $component->assertSet('showUndoDialog', false)->assertSet('pendingInvoiceId', null);
});

test('dismissing the undo dialog closes it and keeps the collection (T-8)', function () {
    [$order, $collected] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    InvoicesPanel::open($order)->call('confirmUndoCollection', $collected->id)->call('cancelUndo')
        ->assertSet('showUndoDialog', false)->assertSet('pendingInvoiceId', null);

    expect($collected->fresh()->isCollected())->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// T-9 -- every action needs its own ability
// ---------------------------------------------------------------------------------------------

test('without invoices.send no send button exists per invoice or for the order, and the openers open nothing (T-9)', function () {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.collect', 'invoices.create']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect($html)->not->toContain('data-test="send-invoice-'.$collected->id.'"')
        ->and($html)->not->toContain('data-test="send-invoice-'.$open->id.'"')
        ->and($html)->not->toContain('data-test="send-order-invoices"')
        ->and($html)->toContain('data-test="collect-invoice-'.$open->id.'"');

    $component->call('confirmSendInvoice', $open->id)->assertSet('showInvoiceSendConfirm', false)->assertSet('pendingInvoiceId', null)
        ->call('confirmSendOrderInvoices')->assertSet('showOrderSendConfirm', false);
});

test('without invoices.collect no collect or undo button exists and the openers open nothing (T-9)', function () {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.send', 'invoices.create']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    foreach ([$collected, $open] as $invoice) {
        expect($html)->not->toContain('data-test="collect-invoice-'.$invoice->id.'"')
            ->and($html)->not->toContain('data-test="undo-invoice-'.$invoice->id.'"');
    }

    $component->call('openCollectModal', $open->id)->assertSet('showCollectModal', false)->assertSet('pendingInvoiceId', null)
        ->call('confirmUndoCollection', $collected->id)->assertSet('showUndoDialog', false)->assertSet('pendingInvoiceId', null);
});

test('a holder of invoices.collect sees collect enabled on the open invoice and undo enabled on the collected one, each disabled with its reason on the other (T-9)', function () {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect(OrdersUi::enabled($html, 'collect-invoice-'.$open->id))->toBeTrue()
        ->and(OrdersUi::enabled($html, 'undo-invoice-'.$collected->id))->toBeTrue()
        ->and(OrdersUi::disabled($html, 'collect-invoice-'.$collected->id))->toBeTrue()
        ->and(InvoicesPanel::row($html, $collected->id))->toContain(e(__('invoices.errors.already_collected')))
        ->and(OrdersUi::disabled($html, 'undo-invoice-'.$open->id))->toBeTrue()
        ->and(InvoicesPanel::row($html, $open->id))->toContain(e(__('invoices.errors.not_collected')));
});

test('losing a permission after a dialog opened gets a 403 from the write, one logged refusal and no change (T-9)', function (string $ability, string $revoked) {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    Delivering::deliver($open, 'failed');
    $actor = InvoicesPanel::actor(['invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect']);
    $this->withoutExceptionHandling();

    $component = InvoicesPanel::open($order);

    match ($ability) {
        'send' => $component->call('confirmSendInvoice', $open->id),
        'collect' => $component->call('openCollectModal', $open->id),
        'uncollect' => $component->call('confirmUndoCollection', $collected->id),
    };

    $actor->revokePermissionTo($revoked);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Log::spy();

    $write = match ($ability) {
        'send' => 'sendInvoice',
        'collect' => 'collectInvoice',
        'uncollect' => 'undoCollection',
    };

    expect(fn () => $component->call($write))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === $ability)
        ->once();
    expect(InvoiceDelivery::query()->where('invoice_id', $open->id)->count())->toBe(1)
        ->and($open->fresh()->isCollected())->toBeFalse()
        ->and($collected->fresh()->isCollected())->toBeTrue();
})->with([
    'send' => ['send', 'invoices.send'],
    'collect' => ['collect', 'invoices.collect'],
    'undo' => ['uncollect', 'invoices.collect'],
]);

test('a user without invoices.send forcing the order-level send gets a 403, one logged refusal and no delivery (T-9)', function () {
    $order = Invoicing::thousandOrder();
    Delivering::invoice($order);
    $actor = InvoicesPanel::actor(['invoices.view', 'invoices.collect']);
    $this->withoutExceptionHandling();
    Log::spy();

    $component = InvoicesPanel::open($order)->call('confirmSendOrderInvoices');

    expect(fn () => $component->call('sendOrderInvoices'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'send')
        ->once();
    expect(InvoiceDelivery::query()->count())->toBe(0);
});

test('rendering the order page logs no refusal, for a viewer of invoices without send or collect and for a full holder alike (T-9)', function (array $permissions) {
    [$order] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor($permissions);
    Log::spy();

    InvoicesPanel::open($order);
    $this->get(route('orders.show', $order))->assertOk();

    Log::shouldNotHaveReceived('warning');
})->with([
    'view only' => [['invoices.view']],
    'holder of everything' => [['invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect']],
]);

test('a viewer without invoices.collect who opens the collect modal from the client gets no method list and logs no refusal (T-9, Phase 4 N-1)', function () {
    [$order] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view']);
    Log::spy();

    InvoicesPanel::open($order)
        ->set('showCollectModal', true)
        ->set('collectPaymentMethodId', PaymentMethod::query()->value('id'))
        ->assertOk()
        ->assertSet('collectType', '');

    Log::shouldNotHaveReceived('warning');
});

// ---------------------------------------------------------------------------------------------
// T-10 -- ids are scoped and locked (FD-7)
// ---------------------------------------------------------------------------------------------

test('an opener given an invoice of another order or an unknown id opens nothing and stores no id (T-10)', function (string $opener, bool $foreignCollected) {
    [$order] = InvoicesPanel::partlyCollected();
    [, $foreignCollectedInvoice, $foreignOpen] = InvoicesPanel::partlyCollected();
    $foreign = $foreignCollected ? $foreignCollectedInvoice : $foreignOpen;
    InvoicesPanel::actor(['invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect']);

    $flag = ['confirmSendInvoice' => 'showInvoiceSendConfirm', 'openCollectModal' => 'showCollectModal', 'confirmUndoCollection' => 'showUndoDialog'][$opener];

    foreach ([$foreign->id, (string) Str::uuid()] as $id) {
        InvoicesPanel::open($order)->call($opener, $id)->assertSet($flag, false)->assertSet('pendingInvoiceId', null)->assertSet('pendingInvoiceAction', '');
    }
})->with([
    'send' => ['confirmSendInvoice', false],
    'collect' => ['openCollectModal', false],
    'undo' => ['confirmUndoCollection', true],
]);

test('the pending invoice id and action are locked against client writes (T-10)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    [, , $foreignOpen] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.collect']);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);

    expect(fn () => $component->set('pendingInvoiceId', $foreignOpen->id))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $component->set('pendingInvoiceAction', 'undo'))->toThrow(CannotUpdateLockedPropertyException::class);
    expect($foreignOpen->fresh()->isCollected())->toBeFalse();
});

test('a writer called without an opener is a silent no-op, whatever the ability (T-10)', function (string $writer) {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect']);

    InvoicesPanel::open($order)->call($writer);

    expect(InvoiceDelivery::query()->count())->toBe(0)
        ->and($open->fresh()->isCollected())->toBeFalse()
        ->and($collected->fresh()->isCollected())->toBeTrue();
})->with(['sendInvoice', 'collectInvoice', 'undoCollection']);

test('a writer re-loads the invoice scoped to the order: one that left the order after the dialog opened is not written (T-10)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    $other = Invoicing::thousandOrder();
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $component = InvoicesPanel::open($order)->call('openCollectModal', $open->id);

    DB::table('invoices')->where('id', $open->id)->update(['order_id' => $other->id]);

    $component->call('collectInvoice');

    expect(DB::table('invoices')->where('id', $open->id)->value('collected_at'))->toBeNull();
    $component->assertSet('showCollectModal', false)->assertSet('pendingInvoiceId', null);
});

test('a cancelled order disables collect with the action reason (T-9)', function () {
    $order = Collecting::order('1000.00', ['status' => OrderStatus::Cancelled]);
    $open = Collecting::invoice($order, '600.00');
    InvoicesPanel::actor(ACTIONS_COLLECTOR);

    $row = InvoicesPanel::row(InvoicesPanel::open($order)->html(), $open->id);

    expect(OrdersUi::disabled($row, 'collect-invoice-'.$open->id))->toBeTrue()
        ->and($row)->toContain(e(__('invoices.errors.collection_cancelled')));
});
