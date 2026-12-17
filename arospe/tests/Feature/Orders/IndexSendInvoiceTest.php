<?php

// Story 0109a (T-1..T-10, T-12..T-15) -- the invoice send button and confirmation dialog on the orders
// list (App\Livewire\Orders\Index). Phase 3 red step: the members confirmSendInvoices,
// dismissSendInvoices, sendInvoices, canSendInvoices, canCreateInvoices, confirmingSendRow,
// showSendConfirm and confirmingSendOrderId, the row key `invoiceSend`, the `send-invoice-{id}`
// buttons, the dialog and the `orders.invoice_send.*` lang keys do not exist yet (T-11, the
// reflection allow-list, lives in IndexTest.php).
//
// Every probe works on RENDERED html by data-test hook. Every actor is a non-Super-Admin (a Super
// Admin makes "disabled"/"absent" assertions false negatives). Helpers are prefixed `sendIdx`
// (global Pest helpers collide across this directory). Real RolePermissionSeeder roles,
// Notification::fake() and Pdf::fake() as story 0104's tests do (Delivering::prepare()).

use App\Livewire\Orders\Index;
use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    Delivering::prepare();
});

/**
 * Sign in a non-Super-Admin holding orders.view plus the given permissions.
 *
 * @param  array<int, string>  $permissions
 */
function sendIdxActor(array $permissions = ['invoices.send', 'invoices.create'], string $locale = 'en'): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $actor = MarkAsPaidUi::actor(array_merge(['orders.view'], $permissions), $locale);
    test()->actingAs($actor);

    return $actor;
}

/**
 * The order's standard invoice, issued and never sent.
 */
function sendIdxNeverSent(?Order $order = null): Order
{
    $order ??= Invoicing::thousandOrder();
    Delivering::invoice($order);

    return $order->fresh();
}

/**
 * The order's standard invoice, already sent once.
 */
function sendIdxAlreadySent(): Order
{
    $order = Invoicing::thousandOrder();
    Delivering::deliver(Delivering::invoice($order), 'sent');

    return $order->fresh();
}

/**
 * Seed the per-order send counter the way five recorded sends would (FD-9).
 */
function sendIdxThrottle(Order $order): void
{
    for ($i = 0; $i < 5; $i++) {
        RateLimiter::hit('invoice-send:order:'.$order->id, 3600);
    }
}

function sendIdxToast(Testable $component, string $variant, string $text): Testable
{
    return $component->assertDispatched('toast-show', dataset: ['variant' => $variant], slots: ['text' => $text]);
}

/**
 * The "<button> shows label" or "<button> is disabled with reason" situations of the Gherkin outline.
 * Each row: order builder, label key (enabled button) or null, reason key (disabled button) or null.
 *
 * @return array<string, array{0: Closure(): Order, 1: string|null, 2: string|null}>
 */
function sendIdxSituations(): array
{
    return [
        'no invoice' => [fn (): Order => Invoicing::thousandOrder(), 'issue_and_send', null],
        'invoice never sent' => [fn (): Order => sendIdxNeverSent(), 'send', null],
        'only failed deliveries' => [function (): Order {
            $order = Invoicing::thousandOrder();
            Delivering::deliver(Delivering::invoice($order), 'failed');

            return $order->fresh();
        }, 'send', null],
        'only invoices already sent' => [fn (): Order => sendIdxAlreadySent(), 'resend', null],
        'queued counts as sent' => [function (): Order {
            $order = Invoicing::thousandOrder();
            Delivering::deliver(Delivering::invoice($order), 'queued');

            return $order->fresh();
        }, 'resend', null],
        'out-of-date invoice' => [function (): Order {
            $order = sendIdxNeverSent();
            $order->forceFill(['invoice_out_of_date_at' => now()])->save();

            return $order->fresh();
        }, null, 'invoices.errors.out_of_date'],
        'soft-deleted customer' => [function (): Order {
            $order = sendIdxNeverSent();
            $order->customer->delete();

            return $order->fresh();
        }, null, 'invoices.errors.customer_deleted'],
        'unusable customer e-mail' => [function (): Order {
            $order = sendIdxNeverSent();
            $order->customer->forceFill(['email' => 'not-an-address'])->save();

            return $order->fresh();
        }, null, 'invoices.errors.customer_email_unusable'],
        'issuer data incomplete' => [function (): Order {
            InvoiceSetting::query()->update(['issuer_tax_id' => null]);

            return Invoicing::thousandOrder();
        }, null, 'invoices.errors.issuer_incomplete'],
        'five sends counted in the window' => [function (): Order {
            $order = sendIdxNeverSent();
            sendIdxThrottle($order);

            return $order;
        }, null, 'invoices.errors.send_throttled'],
        'nothing to send' => [fn (): Order => Invoicing::order(lines: []), null, 'invoices.errors.nothing_to_send'],
    ];
}

// ---------------------------------------------------------------------------------------------
// Button states (T-1, T-2)
// ---------------------------------------------------------------------------------------------

test('the row button reflects what can be done, for a manager who may send and issue invoices (T-1)', function (Closure $arrange, ?string $labelKey, ?string $reasonKey) {
    $order = $arrange();
    sendIdxActor(['invoices.send', 'invoices.create']);

    $html = Livewire::test(Index::class)->html();
    $row = MarkAsPaidUi::row($html, $order->id);
    $hook = 'send-invoice-'.$order->id;

    expect(OrdersUi::present($html, $hook))->toBeTrue()
        ->and(str_contains($row, 'data-test="'.$hook.'"'))->toBeTrue();

    if ($labelKey !== null) {
        expect(OrdersUi::enabled($html, $hook))->toBeTrue()
            ->and($row)->toContain(e(__('orders.invoice_send.'.$labelKey)));
    } else {
        expect(OrdersUi::disabled($html, $hook))->toBeTrue()
            ->and($row)->toContain(e(__($reasonKey)))
            ->and($row)->not->toContain($reasonKey);
    }
})->with(sendIdxSituations());

test('a manager who may send but not issue invoices sees the same states, except that "Issue and send" is disabled with the needs-create reason (T-1)', function () {
    $orders = [
        'invoiced' => sendIdxNeverSent(),
        'sent' => sendIdxAlreadySent(),
        'blank' => Invoicing::thousandOrder(),
    ];
    sendIdxActor(['invoices.send']);

    $html = Livewire::test(Index::class)->html();

    expect(OrdersUi::enabled($html, 'send-invoice-'.$orders['invoiced']->id))->toBeTrue()
        ->and(MarkAsPaidUi::row($html, $orders['invoiced']->id))->toContain(e(__('orders.invoice_send.send')))
        ->and(OrdersUi::enabled($html, 'send-invoice-'.$orders['sent']->id))->toBeTrue()
        ->and(MarkAsPaidUi::row($html, $orders['sent']->id))->toContain(e(__('orders.invoice_send.resend')))
        ->and(OrdersUi::disabled($html, 'send-invoice-'.$orders['blank']->id))->toBeTrue()
        ->and(MarkAsPaidUi::row($html, $orders['blank']->id))->toContain(e(__('orders.invoice_send.needs_create')));
});

test('a user without invoices.send gets no send button on any row, whatever the order state (T-2)', function (array $permissions, Closure $arrange) {
    $order = $arrange();
    sendIdxActor($permissions);

    $html = Livewire::test(Index::class)->html();

    expect(MarkAsPaidUi::row($html, $order->id))->not->toBe('');
    expect($html)->not->toContain('data-test="send-invoice-'.$order->id.'"')
        ->and($html)->not->toContain('data-test="send-invoice-')
        ->and($html)->not->toContain(e(__('orders.invoice_send.send')))
        ->and($html)->not->toContain(e(__('orders.invoice_send.resend')));
})->with([
    'view only' => [[]],
    'invoices.create and invoices.view only' => [['invoices.create', 'invoices.view']],
])->with([
    'no invoice' => [fn (): Order => Invoicing::thousandOrder()],
    'never sent' => [fn (): Order => sendIdxNeverSent()],
    'already sent' => [fn (): Order => sendIdxAlreadySent()],
    'out of date' => [function (): Order {
        $order = sendIdxNeverSent();
        $order->forceFill(['invoice_out_of_date_at' => now()])->save();

        return $order->fresh();
    }],
]);

// ---------------------------------------------------------------------------------------------
// Sending (T-3, T-4, T-5)
// ---------------------------------------------------------------------------------------------

test('confirming the send of an invoice never sent queues one original, closes the dialog and toasts the number and the e-mail (T-3)', function () {
    $order = sendIdxNeverSent();
    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $email = $order->customer->email;
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    $component->assertSet('showSendConfirm', true)->assertSet('confirmingSendOrderId', $order->id);

    $dialog = $component->html();
    expect($dialog)->toContain(e(__('orders.invoice_send.dialog_title', ['number' => $order->order_number])))
        ->and($dialog)->toContain(e(__('orders.invoice_send.dialog_original', ['email' => $email])));

    $component->call('sendInvoices');

    $delivery = InvoiceDelivery::query()->sole();

    expect($delivery->invoice_id)->toBe($invoice->id)
        ->and($delivery->is_copy)->toBeFalse()
        ->and($delivery->recipient_email)->toBe($email);

    $component->assertSet('showSendConfirm', false)->assertSet('confirmingSendOrderId', null);
    sendIdxToast($component, 'success', __('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]));
});

test('after the send the row offers "Resend (copy)" without a reload (T-3)', function () {
    $order = sendIdxNeverSent();
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id)->call('sendInvoices');

    expect(MarkAsPaidUi::row($component->html(), $order->id))->toContain(e(__('orders.invoice_send.resend')));
});

test('confirming the resend of an invoice already sent queues a copy, and the dialog says so (T-4)', function () {
    $order = sendIdxAlreadySent();
    $email = $order->customer->email;
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    expect($component->html())->toContain(e(__('orders.invoice_send.dialog_copy', ['email' => $email])));

    $component->call('sendInvoices');

    expect(InvoiceDelivery::query()->count())->toBe(2)
        ->and(InvoiceDelivery::query()->latest('id')->first()->is_copy)->toBeTrue();
    sendIdxToast($component, 'success', __('orders.invoice_send.queued', [
        'numbers' => Invoice::query()->where('order_id', $order->id)->sole()->number,
        'email' => $email,
    ]));
});

test('confirming "Issue and send" on an order without an invoice issues one for the whole uninvoiced amount and sends it as the original (T-5)', function () {
    $order = Invoicing::thousandOrder();
    $email = $order->customer->email;
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    $component->assertSet('showSendConfirm', true);
    expect($component->html())->toContain(e(__('orders.invoice_send.dialog_title', ['number' => $order->order_number])))
        ->and($component->html())->toContain($email);

    $component->call('sendInvoices');

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $delivery = InvoiceDelivery::query()->sole();

    expect($invoice->total)->toBe('1000.00')
        ->and($delivery->invoice_id)->toBe($invoice->id)
        ->and($delivery->is_copy)->toBeFalse();
    sendIdxToast($component, 'success', __('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]));
});

// ---------------------------------------------------------------------------------------------
// Refusals after the dialog opened, forged calls and double clicks (T-6..T-10)
// ---------------------------------------------------------------------------------------------

test('a state that turns bad after the dialog opened is refused with a danger toast carrying the action message, and nothing is written (T-6)', function (Closure $spoil, string $messageKey) {
    $order = sendIdxNeverSent();
    $blank = Invoicing::thousandOrder();
    sendIdxActor();
    $invoicesBefore = Invoice::query()->count();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);
    $component->assertSet('showSendConfirm', true);

    $spoil($order);

    $component->call('sendInvoices');

    sendIdxToast($component, 'danger', __($messageKey));
    $component->assertSet('showSendConfirm', false)->assertSet('confirmingSendOrderId', null);

    expect(InvoiceDelivery::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(Invoice::query()->where('order_id', $blank->id)->count())->toBe(0);
})->with([
    'unusable e-mail' => [fn (Order $order) => $order->customer->forceFill(['email' => 'not-an-address'])->save(), 'invoices.errors.customer_email_unusable'],
    'soft-deleted customer' => [fn (Order $order) => $order->customer->delete(), 'invoices.errors.customer_deleted'],
    'out of date' => [fn (Order $order) => $order->forceFill(['invoice_out_of_date_at' => now()])->save(), 'invoices.errors.out_of_date'],
    'throttled' => [fn (Order $order) => sendIdxThrottle($order), 'invoices.errors.send_throttled'],
]);

test('"Issue and send" refused after the dialog opened because the issuer data went incomplete issues no invoice (T-6)', function () {
    $order = Invoicing::thousandOrder();
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);
    InvoiceSetting::query()->update(['issuer_tax_id' => null]);

    $component->call('sendInvoices');

    sendIdxToast($component, 'danger', __('invoices.errors.issuer_incomplete'));
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceDelivery::query()->count())->toBe(0);
});

test('calling sendInvoices twice after one confirm sends one original, and the second call is a silent no-op (T-7)', function () {
    $order = sendIdxNeverSent();
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);
    $component->call('sendInvoices')->call('sendInvoices');

    expect(InvoiceDelivery::query()->count())->toBe(1)
        ->and(InvoiceDelivery::query()->sole()->is_copy)->toBeFalse();
    $component->assertSet('confirmingSendOrderId', null)->assertSet('showSendConfirm', false);
});

test('confirmSendInvoices with an unlisted id or a row that cannot be sent opens nothing and stores no id (T-8)', function (Closure $arrange, bool $withCreate) {
    $order = $arrange();
    sendIdxActor($withCreate ? ['invoices.send', 'invoices.create'] : ['invoices.send']);

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order?->id ?? (string) Str::uuid());

    $component->assertSet('showSendConfirm', false)->assertSet('confirmingSendOrderId', null);
})->with([
    'unlisted id' => [fn (): ?Order => null, true],
    'out-of-date row' => [function (): Order {
        $order = sendIdxNeverSent();
        $order->forceFill(['invoice_out_of_date_at' => now()])->save();

        return $order;
    }, true],
    'nothing to send' => [fn (): Order => Invoicing::order(lines: []), true],
    'throttled row' => [function (): Order {
        $order = sendIdxNeverSent();
        sendIdxThrottle($order);

        return $order;
    }, true],
    'issue and send without invoices.create' => [fn (): Order => Invoicing::thousandOrder(), false],
]);

test('the confirming order id is locked against client writes (T-9)', function () {
    $order = sendIdxNeverSent();
    $other = sendIdxNeverSent();
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    expect(fn () => $component->set('confirmingSendOrderId', $other->id))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('dismissing the dialog closes it and clears the id, sending nothing', function () {
    $order = sendIdxNeverSent();
    sendIdxActor();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id)->call('dismissSendInvoices');

    $component->assertSet('showSendConfirm', false)->assertSet('confirmingSendOrderId', null);
    expect(InvoiceDelivery::query()->count())->toBe(0);
});

test('an actor without invoices.send forging the opener and sendInvoices gets a 403, one logged refusal and no delivery (T-10)', function () {
    $order = sendIdxNeverSent();
    $actor = sendIdxActor([]);
    $this->withoutExceptionHandling();
    Log::spy();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    expect(fn () => $component->call('sendInvoices'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'send'
            && ($context['target_type'] ?? null) === 'order'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
    expect(InvoiceDelivery::query()->count())->toBe(0);
});

test('losing invoices.create after the "Issue and send" dialog opened gets a 403, one logged refusal and no invoice (T-10)', function () {
    $order = Invoicing::thousandOrder();
    $actor = sendIdxActor(['invoices.send', 'invoices.create']);
    $this->withoutExceptionHandling();

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);
    $component->assertSet('showSendConfirm', true);

    $actor->revokePermissionTo('invoices.create');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Log::spy();

    expect(fn () => $component->call('sendInvoices'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['ability'] ?? null) === 'create'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceDelivery::query()->count())->toBe(0);
});

test('rendering the list logs no refusal, for a view-only actor and a sender alike', function (array $permissions) {
    sendIdxNeverSent();
    sendIdxActor($permissions);
    Log::spy();

    Livewire::test(Index::class);
    $this->get(route('orders.index'))->assertOk();

    Log::shouldNotHaveReceived('warning');
})->with([
    'view-only' => [[]],
    'sender' => [['invoices.send']],
]);

// ---------------------------------------------------------------------------------------------
// Query budget (T-12)
// ---------------------------------------------------------------------------------------------

test('the list render runs the same number of statements with 20 invoiced orders as with 2 (T-12)', function () {
    $build = function (int $count): void {
        for ($i = 0; $i < $count; $i++) {
            $order = Invoicing::thousandOrder();
            $invoice = Delivering::invoice($order);

            if ($i % 2 === 0) {
                Delivering::deliver($invoice, 'sent');
            }
        }
    };
    $measure = function (): int {
        $statements = 0;
        $armed = false;
        DB::listen(function () use (&$statements, &$armed): void {
            if ($armed) {
                $statements++;
            }
        });

        Livewire::test(Index::class);
        $armed = true;
        Livewire::test(Index::class)->html();
        $armed = false;

        return $statements;
    };

    sendIdxActor();
    $build(2);
    $withTwo = $measure();
    $build(18);
    $withTwenty = $measure();

    expect(Order::query()->count())->toBe(20)
        ->and($withTwo)->toBeGreaterThan(0)
        ->and($withTwenty)->toBe($withTwo);
});

// ---------------------------------------------------------------------------------------------
// The issued-but-not-queued refusal (T-13)
// ---------------------------------------------------------------------------------------------

test('an invoice issued but not queued is reported with a warning toast, exists, and the row now offers "Send invoice" (T-13)', function () {
    $order = Invoicing::thousandOrder();
    sendIdxActor();
    $armed = false;

    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($query->sql), 'insert into `invoice_deliveries`')) {
            throw new RuntimeException('delivery recording failed');
        }
    });

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    $armed = true;
    $component->call('sendInvoices');
    $armed = false;

    sendIdxToast($component, 'warning', __('orders.invoice_send.issued_not_queued'));
    $component->assertSet('showSendConfirm', false)->assertSet('confirmingSendOrderId', null);

    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(InvoiceDelivery::query()->count())->toBe(0);

    $row = MarkAsPaidUi::row($component->html(), $order->id);

    expect($row)->toContain(e(__('orders.invoice_send.send')))
        ->and($row)->not->toContain(e(__('orders.invoice_send.issue_and_send')));
});

// ---------------------------------------------------------------------------------------------
// Privacy (T-14) and localisation (T-15)
// ---------------------------------------------------------------------------------------------

test('the recipient e-mail is neither component state nor part of any log line (T-14)', function () {
    $order = sendIdxNeverSent();
    $email = $order->customer->email;
    sendIdxActor();
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    $component = Livewire::test(Index::class)->call('confirmSendInvoices', $order->id);

    $state = json_encode(get_object_vars($component->instance()));
    expect($state)->not->toContain($email);

    $component->call('sendInvoices');

    $state = json_encode(get_object_vars($component->instance()));
    expect($state)->not->toContain($email)
        ->and(implode("\n", $lines))->not->toContain($email);
});

test('the invoice_send lang keys exist in English and Spanish with the same set, and no raw key is rendered (T-15)', function () {
    $keys = ['issue_and_send', 'send', 'resend', 'needs_create', 'dialog_title', 'dialog_original', 'dialog_copy', 'dialog_issue', 'dialog_count', 'queued', 'issued_not_queued', 'dialog_dismiss'];
    $missing = [];

    foreach (['en', 'es'] as $locale) {
        foreach ($keys as $key) {
            if (! Lang::has('orders.invoice_send.'.$key, $locale, false)) {
                $missing[] = $locale.':'.$key;
            }
        }
    }

    expect($missing)->toBe([])
        ->and(array_keys(Lang::get('orders.invoice_send', [], 'en')))->toEqualCanonicalizing(array_keys(Lang::get('orders.invoice_send', [], 'es')))
        ->and(Lang::has('invoices.errors.send_throttled', 'es', false))->toBeTrue();
});

test('a Spanish administrator gets the buttons, the dialog and the toast in Spanish, with no raw lang key (T-15)', function () {
    app()->setLocale('es');
    $order = sendIdxNeverSent();
    $email = $order->customer->email;
    Invoicing::thousandOrder();
    sendIdxActor(['invoices.send', 'invoices.create'], 'es');

    $component = Livewire::test(Index::class);
    $list = $component->html();

    expect($list)->toContain(e(__('orders.invoice_send.send', [], 'es')))
        ->and($list)->toContain(e(__('orders.invoice_send.issue_and_send', [], 'es')))
        ->and($list)->not->toContain('orders.invoice_send.');

    $component->call('confirmSendInvoices', $order->id);

    expect($component->html())->toContain(e(__('orders.invoice_send.dialog_original', ['email' => $email], 'es')))
        ->and($component->html())->not->toContain('orders.invoice_send.');

    $component->call('sendInvoices');

    sendIdxToast($component, 'success', __('orders.invoice_send.queued', [
        'numbers' => Invoice::query()->where('order_id', $order->id)->sole()->number,
        'email' => $email,
    ], 'es'));
});
