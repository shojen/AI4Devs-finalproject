<?php

// Story 0109b (B-1..B-5): the invoices panel on the order detail, driven in a real browser.
// SELECTOR STRATEGY: data-test hooks only. Every DOM assertion is followed by a server-side check.
// Multi-step flows are wrapped in retry(3, ..., 250) with the arrangement rebuilt inside the closure.
// No usleep and no networkidle: waits are bounded polls through Execution::instance()->wait().

use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Execution;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Orders\MarkAsPaidUi;

beforeEach(function () {
    Delivering::prepare();
    $this->actingAs(MarkAsPaidUi::actor(['orders.view', 'invoices.view', 'invoices.send', 'invoices.collect']));
});

/**
 * Clear the previous attempt's orders and invoices (invoices restrict deleting their order, so they go first).
 */
function invoicesPanelBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    DB::table('order_payments')->delete();
    Order::query()->delete();
}

/**
 * An order of 1000.00 with a collected invoice of 600.00 and an uncollected one of 400.00 (debt 400.00).
 *
 * @return array{0: Order, 1: Invoice, 2: Invoice}
 */
function invoicesPanelBrowserPartiallyCollected(): array
{
    $order = Collecting::order('1000.00', ['order_number' => 'ORD-PNL-111']);
    $collected = Collecting::invoice($order, '600.00', true);
    $open = Collecting::invoice($order, '400.00');

    return [Collecting::sync($order), $collected, $open];
}

/**
 * An order of 1000.00 fully collected through one invoice (debt 0.00).
 *
 * @return array{0: Order, 1: Invoice}
 */
function invoicesPanelBrowserFullyCollected(): array
{
    $order = Collecting::order('1000.00', ['order_number' => 'ORD-PNL-222']);
    $invoice = Collecting::invoice($order, '1000.00', true);

    return [Collecting::sync($order), $invoice];
}

/**
 * Selector for the collection badge label leaf of an invoice row: an exact-text match, so the "Mark collected"
 * button and the disabled-reason tooltip in the same row never count as the badge.
 */
function invoicesPanelBrowserBadge(Invoice $invoice, string $label): string
{
    return '[data-test="invoice-row-'.$invoice->id.'"] :text-is("'.$label.'")';
}

/**
 * Wait (bounded) until the invoice's collected state in the database equals the expectation.
 */
function invoicesPanelBrowserAwaitCollected(Invoice $invoice, bool $collected): Invoice
{
    for ($attempt = 0; $attempt < 15 && ($invoice->fresh()->collected_at !== null) !== $collected; $attempt++) {
        Execution::instance()->wait(0.2);
    }

    return $invoice->fresh();
}

test('on a phone viewport the invoices stack as cards, the page does not scroll sideways and the download link points at the PDF route (B-1)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        [$order, $collected, $open] = invoicesPanelBrowserPartiallyCollected();

        visit('/orders/'.$order->id)
            ->resize(375, 812)
            ->assertNoJavaScriptErrors()
            ->assertPresent('@invoices-section')
            ->assertScript('document.documentElement.scrollWidth <= document.documentElement.clientWidth', true)
            ->assertScript('document.body.scrollWidth <= window.innerWidth', true)
            // Rows may be rendered twice (table and cards): at least one of each row must be visible, and no table below md.
            ->assertScript("[...document.querySelectorAll('[data-test=\"invoice-row-{$open->id}\"]')].some((el) => el.getClientRects().length > 0)", true)
            ->assertScript("[...document.querySelectorAll('[data-test=\"invoices-section\"] table')].every((el) => el.getClientRects().length === 0)", true)
            ->assertScript("(() => { const link = [...document.querySelectorAll('[data-test=\"download-invoice-{$open->id}\"]')].find((el) => el.getClientRects().length > 0); return link ? link.getAttribute('href') : null; })()", route('invoices.download', $open->id))
            ->assertScript("(() => { const link = [...document.querySelectorAll('[data-test=\"download-invoice-{$open->id}\"]')].find((el) => el.getClientRects().length > 0); return link ? link.getAttribute('target') : null; })()", '_blank')
            ->assertNoJavaScriptErrors();

        expect(route('invoices.download', $open->id))->toContain($open->id)
            ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(2)
            ->and($collected->fresh()->collected_at)->not->toBeNull();
    }, 250);
});

test('a manager marks an invoice collected by choosing method and type, and the debt drops (B-2)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        [$order, , $open] = invoicesPanelBrowserPartiallyCollected();
        $method = Collecting::method();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertSeeIn('@order-debt', '400.00')
            ->click('@collect-invoice-'.$open->id)
            ->assertVisible('@collect-invoice-modal')
            ->select('@collect-method', $method->id)
            ->select('@collect-type', 'transfer')
            ->click('@collect-submit')
            ->assertMissing('@collect-invoice-modal')
            ->assertVisible(invoicesPanelBrowserBadge($open, __('invoices.badges.collected')))
            ->assertMissing('@order-debt')
            ->assertNoJavaScriptErrors();

        $open = invoicesPanelBrowserAwaitCollected($open, true);

        expect($open->collected_at)->not->toBeNull()
            ->and((string) $open->collection_payment_method_id)->toBe((string) $method->id)
            ->and($order->fresh()->debt())->toBe('0.00');
    }, 250);
});

test('a manager undoes a collection from the confirmation dialog, and the debt grows (B-3)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        [$order, $invoice] = invoicesPanelBrowserFullyCollected();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertVisible(invoicesPanelBrowserBadge($invoice, __('invoices.badges.collected')))
            ->assertMissing('@order-debt')
            ->click('@undo-invoice-'.$invoice->id)
            ->assertVisible('@confirm-dialog-undo-collection')
            ->click('@confirm-dialog-undo-collection-confirm')
            ->assertMissing('@confirm-dialog-undo-collection')
            ->assertVisible(invoicesPanelBrowserBadge($invoice, __('invoices.badges.not_collected')))
            ->assertSeeIn('@order-debt', '1000.00')
            ->assertNoJavaScriptErrors();

        $invoice = invoicesPanelBrowserAwaitCollected($invoice, false);

        expect($invoice->collected_at)->toBeNull()
            ->and($order->fresh()->debt())->toBe('1000.00');
    }, 250);
});

test('dismissing the undo dialog keeps the invoice collected (B-3)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        [$order, $invoice] = invoicesPanelBrowserFullyCollected();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->click('@undo-invoice-'.$invoice->id)
            ->assertVisible('@confirm-dialog-undo-collection')
            ->click('@confirm-dialog-undo-collection-dismiss')
            ->assertMissing('@confirm-dialog-undo-collection')
            ->assertVisible(invoicesPanelBrowserBadge($invoice, __('invoices.badges.collected')))
            ->assertNoJavaScriptErrors();

        expect($invoice->fresh()->collected_at)->not->toBeNull();
    }, 250);
});

test('a manager resends an already sent invoice from the panel as a copy and sees the confirmation toast (B-4)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        $order = Order::factory()->create(['order_number' => 'ORD-PNL-333']);
        $invoice = Delivering::invoice($order);
        Delivering::deliver($invoice, 'sent');
        $email = Delivering::addressOf($invoice);
        $before = InvoiceDelivery::query()->count();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertSeeIn('@send-invoice-'.$invoice->id, __('invoices.panel.resend'))
            ->click('@send-invoice-'.$invoice->id)
            ->assertVisible('@send-invoice-dialog')
            ->assertSeeIn('@send-invoice-dialog', $invoice->number)
            ->assertSeeIn('@send-invoice-dialog', __('orders.invoice_send.dialog_copy', ['email' => $email]))
            ->click('@send-invoice-confirm')
            ->assertMissing('@send-invoice-dialog')
            ->assertSee(__('orders.invoice_send.queued', ['numbers' => $invoice->number, 'email' => $email]))
            ->assertNoJavaScriptErrors();

        for ($attempt = 0; $attempt < 10 && InvoiceDelivery::query()->count() === $before; $attempt++) {
            Execution::instance()->wait(0.2);
        }

        expect(InvoiceDelivery::query()->count())->toBe($before + 1)
            ->and(InvoiceDelivery::query()->latest('id')->first()->is_copy)->toBeTrue();
    }, 250);
});

test('the collection badges and the debt line are readable in dark mode (B-5)', function () {
    retry(3, function () {
        invoicesPanelBrowserReset();
        [$order, $collected, $open] = invoicesPanelBrowserPartiallyCollected();

        $contrast = <<<'JS'
            (() => {
                const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                const toRgba = (value) => {
                    context.clearRect(0, 0, 1, 1);
                    context.fillStyle = '#000';
                    context.fillStyle = value;
                    context.fillRect(0, 0, 1, 1);
                    const [r, g, b, a] = context.getImageData(0, 0, 1, 1).data;
                    return [r, g, b, a / 255];
                };
                const luminance = ([r, g, b]) => {
                    const [lr, lg, lb] = [r, g, b].map((channel) => {
                        const scaled = channel / 255;
                        return scaled <= 0.03928 ? scaled / 12.92 : Math.pow((scaled + 0.055) / 1.055, 2.4);
                    });
                    return 0.2126 * lr + 0.7152 * lg + 0.0722 * lb;
                };
                const backgroundOf = (element) => {
                    const layers = [];
                    for (let node = element; node; node = node.parentElement) {
                        const layer = toRgba(getComputedStyle(node).backgroundColor);
                        if (layer[3] > 0) {
                            layers.push(layer);
                        }
                    }
                    let base = [24, 24, 27];
                    for (const [r, g, b, a] of layers.reverse()) {
                        base = [r * a + base[0] * (1 - a), g * a + base[1] * (1 - a), b * a + base[2] * (1 - a)];
                    }
                    return base;
                };
                const ratio = (element) => {
                    const a = luminance(toRgba(getComputedStyle(element).color));
                    const b = luminance(backgroundOf(element));
                    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
                };
                const labelled = (scope, text) => [...document.querySelectorAll(scope + ' *')]
                    .filter((el) => el.getClientRects().length > 0 && el.children.length === 0 && el.textContent.trim() === text);
                const targets = [
                    ...document.querySelectorAll('[data-test="order-debt"]'),
                    ...labelled('[data-test="invoice-row-COLLECTED"]', 'COLLECTED_LABEL'),
                    ...labelled('[data-test="invoice-row-OPEN"]', 'NOT_COLLECTED_LABEL'),
                ];
                return targets.length >= 3 && targets.every((el) => ratio(el) >= 3);
            })()
            JS;

        $script = strtr($contrast, [
            'COLLECTED_LABEL' => __('invoices.badges.collected'),
            'NOT_COLLECTED_LABEL' => __('invoices.badges.not_collected'),
            'COLLECTED' => $collected->id,
            'OPEN' => $open->id,
        ]);

        visit('/orders/'.$order->id)
            ->inDarkMode()
            ->assertNoJavaScriptErrors()
            ->assertVisible('@order-debt')
            ->assertVisible(invoicesPanelBrowserBadge($collected, __('invoices.badges.collected')))
            ->assertVisible(invoicesPanelBrowserBadge($open, __('invoices.badges.not_collected')))
            ->assertScript($script, true)
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->debt())->toBe('400.00')
            ->and(PaymentMethod::query()->count())->toBeGreaterThanOrEqual(1);
    }, 250);
});
