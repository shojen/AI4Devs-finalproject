<?php

// Story 0110a (B-7): collecting and undoing a collection from a Billing row. Hooks only:
// collect-invoice-{id}, undo-invoice-{id}, collect-invoice-modal, collect-method, collect-type,
// collect-submit, collect-error, confirm-dialog-undo-collection(-confirm|-dismiss). Multi-step flows
// run in retry(3, ..., 250) with the arrangement rebuilt inside the closure. No usleep, no
// networkidle: bounded polls through Execution::instance()->wait().

use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Execution;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Orders\MarkAsPaidUi;

beforeEach(function () {
    Delivering::prepare();
    $this->actingAs(MarkAsPaidUi::actor(['invoices.view', 'invoices.collect', 'orders.view']));
});

/**
 * Clear the previous attempt's data (invoices restrict deleting their order, so they go first).
 */
function collectBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    DB::table('order_payments')->delete();
    Order::query()->delete();
}

/**
 * One invoice covering its whole order, optionally already collected.
 */
function collectBrowserInvoice(bool $collected): Invoice
{
    $order = Collecting::order('1000.00', ['order_number' => 'ORD-BILL-110A']);
    $invoice = Collecting::invoice($order, '1000.00', $collected);
    Collecting::sync($order);

    return $invoice->refresh();
}

/**
 * Selector for the collection badge label leaf of an invoice row (exact text, so the buttons never match).
 */
function collectBrowserBadge(Invoice $invoice, string $label): string
{
    return '[data-test="invoice-row-'.$invoice->id.'"] :text-is("'.$label.'")';
}

/**
 * Wait (bounded) until the invoice's collected state in the database equals the expectation.
 */
function collectBrowserAwaitCollected(Invoice $invoice, bool $collected): Invoice
{
    for ($attempt = 0; $attempt < 15 && ($invoice->fresh()->collected_at !== null) !== $collected; $attempt++) {
        Execution::instance()->wait(0.2);
    }

    return $invoice->fresh();
}

test('a manager collects an invoice from Billing by choosing method and type, and the row turns collected (B-7)', function () {
    retry(3, function () {
        collectBrowserReset();
        $invoice = collectBrowserInvoice(false);
        $method = Collecting::method();

        visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->click('@collect-invoice-'.$invoice->id)
            ->assertVisible('@collect-invoice-modal')
            ->select('@collect-method', $method->id)
            ->select('@collect-type', 'transfer')
            ->click('@collect-submit')
            ->assertMissing('@collect-invoice-modal')
            ->assertVisible(collectBrowserBadge($invoice, __('invoices.badges.collected')))
            ->assertNoJavaScriptErrors();

        $invoice = collectBrowserAwaitCollected($invoice, true);

        expect($invoice->collected_at)->not->toBeNull()
            ->and((string) $invoice->collection_payment_method_id)->toBe((string) $method->id);
    }, 250);
});

test('when the order became out of date after the dialog opened, the refusal shows inside the open dialog (B-7)', function () {
    retry(3, function () {
        collectBrowserReset();
        $invoice = collectBrowserInvoice(false);
        $method = Collecting::method();

        $page = visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->click('@collect-invoice-'.$invoice->id)
            ->assertVisible('@collect-invoice-modal')
            ->select('@collect-method', $method->id);

        Order::query()->whereKey($invoice->order_id)->update(['invoice_out_of_date_at' => now()]);

        $page->click('@collect-submit')
            ->assertVisible('@collect-error')
            ->assertSeeIn('@collect-error', __('invoices.errors.out_of_date'))
            ->assertVisible('@collect-invoice-modal')
            ->assertNoJavaScriptErrors();

        expect($invoice->fresh()->collected_at)->toBeNull();
    }, 250);
});

test('a manager undoes a collection: the dialog warns, dismissing keeps it, confirming reverses it (B-7)', function () {
    retry(3, function () {
        collectBrowserReset();
        $invoice = collectBrowserInvoice(true);

        visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->assertVisible(collectBrowserBadge($invoice, __('invoices.badges.collected')))
            ->click('@undo-invoice-'.$invoice->id)
            ->assertVisible('@confirm-dialog-undo-collection')
            ->assertSeeIn('@confirm-dialog-undo-collection', $invoice->number)
            ->click('@confirm-dialog-undo-collection-dismiss')
            ->assertMissing('@confirm-dialog-undo-collection')
            ->assertVisible(collectBrowserBadge($invoice, __('invoices.badges.collected')))
            ->click('@undo-invoice-'.$invoice->id)
            ->assertVisible('@confirm-dialog-undo-collection-confirm')
            ->click('@confirm-dialog-undo-collection-confirm')
            ->assertMissing('@confirm-dialog-undo-collection')
            ->assertVisible(collectBrowserBadge($invoice, __('invoices.badges.not_collected')))
            ->assertNoJavaScriptErrors();

        expect(collectBrowserAwaitCollected($invoice, false)->collected_at)->toBeNull();
    }, 250);
});

test('an undo refused because the order was refunded after the dialog opened closes it and shows a danger toast (B-7)', function () {
    retry(3, function () {
        collectBrowserReset();
        $invoice = collectBrowserInvoice(true);

        $page = visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->click('@undo-invoice-'.$invoice->id)
            ->assertVisible('@confirm-dialog-undo-collection-confirm');

        Order::query()->whereKey($invoice->order_id)->update(['refunded_amount' => '10.00']);

        $page->click('@confirm-dialog-undo-collection-confirm')
            ->assertMissing('@confirm-dialog-undo-collection')
            ->assertSee(__('invoices.errors.undo_has_refund'))
            ->assertVisible(collectBrowserBadge($invoice, __('invoices.badges.collected')))
            ->assertNoJavaScriptErrors();

        expect($invoice->fresh()->collected_at)->not->toBeNull();
    }, 250);
});
