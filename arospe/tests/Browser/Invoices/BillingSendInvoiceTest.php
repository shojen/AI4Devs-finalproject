<?php

// Story 0110 (B-5): sending an invoice from a Billing row. Hooks only: send-invoice-{id},
// send-invoice-dialog, send-invoice-confirm, send-invoice-dismiss (the invoice id, not the order
// id). Multi-step flows run in retry(3, ..., 250) with the arrangement rebuilt inside the closure.
// No usleep, no networkidle: bounded polls through Execution::instance()->wait().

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
    $this->actingAs(MarkAsPaidUi::actor(['invoices.view', 'invoices.send', 'orders.view']));
});

/**
 * Clear the previous attempt's data (invoices restrict deleting their order, so they go first).
 */
function billingSendBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    Order::query()->delete();
}

/**
 * One issued invoice that was never sent.
 */
function billingSendBrowserInvoice(): Invoice
{
    $order = Invoicing::thousandOrder(['order_number' => 'ORD-BILL-110']);

    return Delivering::invoice($order);
}

test('a manager dismisses the send dialog once, then confirms and the row offers resend (B-5)', function () {
    retry(3, function () {
        billingSendBrowserReset();
        $invoice = billingSendBrowserInvoice();
        $email = Delivering::addressOf($invoice);

        visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->assertSeeIn('@send-invoice-'.$invoice->id, __('invoices.panel.send'))
            ->click('@send-invoice-'.$invoice->id)
            ->assertVisible('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-dialog', $invoice->number)
            ->assertSeeIn('@send-invoice-dialog', $email)
            ->click('@send-invoice-dismiss')
            ->assertMissing('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-'.$invoice->id, __('invoices.panel.send'))
            ->click('@send-invoice-'.$invoice->id)
            ->assertVisible('@send-invoice-confirm')
            ->click('@send-invoice-confirm')
            ->assertMissing('@send-invoice-dialog')
            ->assertSee(__('invoices.index.send.sent_original', ['number' => $invoice->number]))
            ->assertSeeIn('@send-invoice-'.$invoice->id, __('invoices.panel.resend'))
            ->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(1)
            ->and(InvoiceDelivery::query()->sole()->is_copy)->toBeFalse();
    }, 250);
});

test('two rapid clicks on confirm send exactly one original (B-5)', function () {
    retry(3, function () {
        billingSendBrowserReset();
        $invoice = billingSendBrowserInvoice();

        $page = visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->click('@send-invoice-'.$invoice->id)
            ->assertVisible('@send-invoice-confirm');

        $page->script("(() => { const button = document.querySelector('[data-test=\"send-invoice-confirm\"]'); button.click(); button.click(); })()");

        $page->assertMissing('@send-invoice-dialog');

        for ($attempt = 0; $attempt < 10 && InvoiceDelivery::query()->count() === 0; $attempt++) {
            Execution::instance()->wait(0.2);
        }
        Execution::instance()->wait(0.5);

        $page->assertNoJavaScriptErrors();

        expect(InvoiceDelivery::query()->count())->toBe(1)
            ->and(InvoiceDelivery::query()->sole()->is_copy)->toBeFalse();
    }, 250);
});
