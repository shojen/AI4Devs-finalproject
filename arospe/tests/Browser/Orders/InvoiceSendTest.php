<?php

// Story 0109a (B-1..B-4): the invoice send button and its confirmation dialog on the orders list,
// driven in a real browser. SELECTOR STRATEGY: data-test hooks only (send-invoice-{id},
// send-invoice-dialog, send-invoice-confirm, send-invoice-dismiss). Each journey asserts the
// in-place state first and follows every DOM assertion with a server-side check. Multi-step flows
// are wrapped in retry(3, ..., 250), this repo's mitigation for the click -> Livewire round trip
// occasionally exceeding the fixed 5000 ms Playwright ceiling; the arrangement is rebuilt inside
// the closure so a retry starts clean. No usleep and no networkidle: the in-process HTTP server
// only runs while the test awaits the browser, so waits are bounded polls through
// Execution::instance()->wait().

use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Execution;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;

beforeEach(function () {
    Delivering::prepare();
    $this->actingAs(MarkAsPaidUi::actor(['orders.view', 'invoices.send', 'invoices.create']));
});

/**
 * Clear the previous attempt's orders and invoices (invoices restrict deleting their order, so they go first).
 */
function invoiceSendBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    Order::query()->delete();
}

/**
 * An order with one issued invoice that was never sent.
 */
function invoiceSendBrowserInvoicedOrder(string $number = 'ORD-INV-111'): Order
{
    $order = Invoicing::thousandOrder(['order_number' => $number]);
    Delivering::invoice($order);

    return $order->fresh();
}

test('a manager sends the invoice from a row after confirming, and the row then offers "Resend (copy)" (B-1)', function () {
    retry(3, function () {
        invoiceSendBrowserReset();
        $order = invoiceSendBrowserInvoicedOrder();
        $invoice = Invoice::query()->where('order_id', $order->id)->sole();
        $email = $order->customer->email;

        visit('/orders')
            ->assertNoJavaScriptErrors()
            ->assertSeeIn('@send-invoice-'.$order->id, __('orders.invoice_send.send'))
            ->click('@send-invoice-'.$order->id)
            ->assertVisible('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-dialog', 'ORD-INV-111')
            ->assertSeeIn('@send-invoice-dialog', $email)
            ->click('@send-invoice-confirm')
            ->assertMissing('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-'.$order->id, __('orders.invoice_send.resend'))
            ->assertSee(__('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]))
            ->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(1)
            ->and(InvoiceDelivery::query()->sole()->is_copy)->toBeFalse();

        visit('/orders')
            ->assertSeeIn('@send-invoice-'.$order->id, __('orders.invoice_send.resend'))
            ->assertNoJavaScriptErrors();
    }, 250);
});

test('dismissing the dialog sends nothing (B-1)', function () {
    retry(3, function () {
        invoiceSendBrowserReset();
        $order = invoiceSendBrowserInvoicedOrder();

        visit('/orders')
            ->assertNoJavaScriptErrors()
            ->click('@send-invoice-'.$order->id)
            ->assertVisible('@send-invoice-dialog')
            ->click('@send-invoice-dismiss')
            ->assertMissing('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-'.$order->id, __('orders.invoice_send.send'))
            ->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(0);
    }, 250);
});

test('two rapid clicks on the confirm button send exactly one original (B-2)', function () {
    retry(3, function () {
        invoiceSendBrowserReset();
        $order = invoiceSendBrowserInvoicedOrder();

        $page = visit('/orders')
            ->assertNoJavaScriptErrors()
            ->click('@send-invoice-'.$order->id)
            ->assertVisible('@send-invoice-confirm');

        $page->script("(() => { const button = document.querySelector('[data-test=\"send-invoice-confirm\"]'); button.click(); button.click(); })()");

        $page->assertMissing('@send-invoice-dialog');

        // Bounded poll: the in-process server only runs while the test awaits the browser.
        for ($attempt = 0; $attempt < 10 && InvoiceDelivery::query()->count() === 0; $attempt++) {
            Execution::instance()->wait(0.2);
        }
        Execution::instance()->wait(0.5);

        $page->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(1)
            ->and(InvoiceDelivery::query()->sole()->is_copy)->toBeFalse();
    }, 250);
});

test('hovering a disabled send button shows why it is disabled (B-3)', function () {
    retry(3, function () {
        invoiceSendBrowserReset();
        $order = invoiceSendBrowserInvoicedOrder();
        $order->forceFill(['invoice_out_of_date_at' => now()])->save();

        // Flux wraps the disabled button in a <ui-tooltip>; the wrapper, not the disabled button, receives the hover.
        visit('/orders')
            ->assertNoJavaScriptErrors()
            ->assertVisible('@send-invoice-'.$order->id)
            ->hover('ui-tooltip:has([data-test="send-invoice-'.$order->id.'"])')
            ->assertSee(__('invoices.errors.out_of_date'))
            ->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(0);
    }, 250);
});

test('on a phone viewport the actions wrap and the page does not scroll horizontally (B-4)', function () {
    retry(3, function () {
        invoiceSendBrowserReset();
        $order = invoiceSendBrowserInvoicedOrder();

        visit('/orders')
            ->resize(375, 812)
            ->assertNoJavaScriptErrors()
            ->assertVisible('@send-invoice-'.$order->id)
            ->assertVisible('@view-order-'.$order->id)
            ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
            ->assertScript('document.body.scrollWidth <= window.innerWidth', true)
            ->assertNoJavaScriptErrors();
    }, 250);
});
