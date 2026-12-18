<?php

// Story 0109c (B-1..B-4): regenerating out-of-date invoices and the refund limit on the order detail, in a real browser.
// SELECTOR STRATEGY: data-test hooks only (`@hook`); every journey ends with a server-side check. Multi-step flows are wrapped
// in retry(3, ..., 250) with the arrangement rebuilt inside the closure. No usleep and no networkidle: waits are bounded
// polls through Execution::instance()->wait(). Refund fixtures are pinned to no tax and no shipping (goods base = invoice total).

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Pest\Browser\Execution;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\FakesPdf;
use Tests\Support\Invoices\Regenerating;
use Tests\Support\Orders\MarkAsPaidUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    FakesPdf::fake();
    $this->actingAs(MarkAsPaidUi::actor([
        'orders.view', 'orders.edit', 'orders.refund',
        'invoices.view', 'invoices.create', 'invoices.collect',
    ]));
});

/**
 * Clear the previous attempt's orders and invoices (invoices restrict deleting their order, so they go first).
 */
function regenerateBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    DB::table('order_payments')->delete();
    DB::table('order_items')->delete();
    Order::query()->delete();
}

/**
 * The owner's worked example (U-10): invoices 600.00 (collected) and 400.00 edited down to 800.00, marked out of date.
 */
function regenerateBrowserWorkedExample(): Order
{
    regenerateBrowserReset();
    [$order] = Regenerating::workedExample();

    return $order;
}

/**
 * A "Partially paid" order of 1000.00 (10 units at 100.00, no tax, no shipping) with 400.00 collected: the refund cap is 400.00.
 *
 * @return array{0: Order, 1: string}
 */
function regenerateBrowserCappedOrder(): array
{
    regenerateBrowserReset();
    $order = Correcting::order(null, null, '0.00', ['status' => OrderStatus::Processing]);
    Correcting::invoice($order, '400.00', true);

    return [$order->fresh(), Correcting::line($order)->id];
}

/**
 * Wait (bounded) until the order's out-of-date mark equals the expectation.
 */
function regenerateBrowserAwaitOutOfDate(Order $order, bool $expected): Order
{
    for ($attempt = 0; $attempt < 25 && ($order->fresh()->invoice_out_of_date_at !== null) !== $expected; $attempt++) {
        Execution::instance()->wait(0.2);
    }

    return $order->fresh();
}

/**
 * JS that is true when every visible text-bearing leaf under the given hooks reaches a 3:1 contrast on its effective background.
 *
 * @param  list<string>  $hooks
 */
function regenerateBrowserContrastScript(array $hooks): string
{
    $selectors = json_encode(array_map(fn (string $hook): string => '[data-test="'.$hook.'"]', $hooks));

    return <<<JS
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
            const scopes = {$selectors}.flatMap((selector) => [...document.querySelectorAll(selector)]);
            const leaves = scopes.flatMap((scope) => [...scope.querySelectorAll('*'), scope])
                .filter((el) => el.getClientRects().length > 0 && el.children.length === 0 && el.textContent.trim() !== '');

            return leaves.length >= 2 && leaves.every((el) => ratio(el) >= 3);
        })()
        JS;
}

test('a manager sees why the invoices are out of date, reads what regeneration does, confirms it and the debt updates (B-1)', function () {
    retry(3, function () {
        $order = regenerateBrowserWorkedExample();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertVisible('@invoice-out-of-date-callout')
            ->assertSeeIn('@invoice-out-of-date-callout', __('orders.invoicing.out_of_date'))
            ->assertEnabled('@regenerate-invoices')
            ->click('@regenerate-invoices')
            ->assertVisible('@confirm-dialog-regenerate')
            ->assertSeeIn('@confirm-dialog-regenerate', '1,000.00')
            ->assertSeeIn('@regenerate-collected', '600.00')
            ->assertSeeIn('@regenerate-uncollected', '200.00')
            ->assertSeeIn('@confirm-dialog-regenerate', __('orders.invoicing.regenerate_warning'))
            ->click('@confirm-dialog-regenerate-confirm')
            ->assertMissing('@confirm-dialog-regenerate')
            ->assertMissing('@invoice-out-of-date-callout')
            ->assertSeeIn('@order-debt', '200.00')
            ->assertNoJavaScriptErrors();

        $order = regenerateBrowserAwaitOutOfDate($order, false);

        expect($order->invoice_out_of_date_at)->toBeNull()
            ->and($order->debt())->toBe('200.00')
            ->and(Regenerating::live($order))->toHaveCount(2);
    }, 250);
});

test('dismissing the regeneration dialog changes nothing (B-1)', function () {
    retry(3, function () {
        $order = regenerateBrowserWorkedExample();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->click('@regenerate-invoices')
            ->assertVisible('@confirm-dialog-regenerate')
            ->click('@confirm-dialog-regenerate-dismiss')
            ->assertMissing('@confirm-dialog-regenerate')
            ->assertVisible('@invoice-out-of-date-callout')
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull()
            ->and(Regenerating::standards($order))->toHaveCount(2);
    }, 250);
});

test('typing units updates the refund total, blocks confirm over the maximum and re-enables it when the units are reduced (B-2)', function () {
    retry(3, function () {
        [$order, $lineId] = regenerateBrowserCappedOrder();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->click('@record-refund')
            ->assertVisible('@refund-limit')
            ->assertSeeIn('@refund-max', '400.00')
            ->assertSeeIn('@refund-unit-price-'.$lineId, '100.00')
            ->assertMissing('@refund-exceeds-cap')
            ->fill('@refund-quantity-'.$lineId, '5')
            ->assertSeeIn('@refund-selected-total', '500.00')
            ->assertVisible('@refund-exceeds-cap')
            ->assertSeeIn('@refund-exceeds-cap', '400.00')
            ->assertDisabled('@refund-confirm')
            ->fill('@refund-quantity-'.$lineId, '4')
            ->assertSeeIn('@refund-selected-total', '400.00')
            ->assertMissing('@refund-exceeds-cap')
            ->assertEnabled('@refund-confirm')
            ->assertNoJavaScriptErrors();

        expect(Correcting::line($order)->refunded_quantity)->toBe(0)
            ->and($order->fresh()->payment_status)->toBe(PaymentStatus::PartiallyPaid);
    }, 250);
});

test('on an out-of-date order the disabled refund button explains itself on hover (B-3)', function () {
    retry(3, function () {
        $order = regenerateBrowserWorkedExample();

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertDisabled('@record-refund')
            // Flux wraps the disabled button in a <ui-tooltip>; the wrapper, not the disabled button, receives the hover.
            ->hover('ui-tooltip:has([data-test="record-refund"])')
            ->assertSee(__('invoices.errors.out_of_date'))
            ->assertMissing('@refund-modal')
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
    }, 250);
});

test('the cancel button of an order with a collected invoice is disabled and explains itself on hover (B-3)', function () {
    retry(3, function () {
        regenerateBrowserReset();
        $order = Correcting::order(null, null, '0.00', ['status' => OrderStatus::Pending]);
        Correcting::invoice($order, '600.00', true);

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertDisabled('@cancel-order')
            ->hover('ui-tooltip:has([data-test="cancel-order"])')
            ->assertSee(__('orders.cancellation.collected_invoices'))
            ->assertMissing('@confirm-dialog-cancel-order')
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->status)->toBe(OrderStatus::Pending);
    }, 250);
});

test('on a phone viewport the out-of-date callout is readable and the page does not scroll sideways (B-4)', function () {
    retry(3, function () {
        $order = regenerateBrowserWorkedExample();

        visit('/orders/'.$order->id)
            ->resize(375, 812)
            ->assertNoJavaScriptErrors()
            ->assertVisible('@invoice-out-of-date-callout')
            ->assertVisible('@regenerate-invoices')
            ->assertScript('document.documentElement.scrollWidth <= document.documentElement.clientWidth', true)
            ->assertScript('document.body.scrollWidth <= window.innerWidth', true)
            ->assertScript("(() => { const box = document.querySelector('[data-test=\"invoice-out-of-date-callout\"]').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; })()", true)
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
    }, 250);
});

test('the out-of-date callout is readable in dark mode (B-4)', function () {
    retry(3, function () {
        $order = regenerateBrowserWorkedExample();

        visit('/orders/'.$order->id)
            ->inDarkMode()
            ->assertNoJavaScriptErrors()
            ->assertVisible('@invoice-out-of-date-callout')
            ->assertScript(regenerateBrowserContrastScript(['invoice-out-of-date-callout']), true)
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
    }, 250);
});

test('on a phone viewport the refund limit block and its warning fit the screen (B-4)', function () {
    retry(3, function () {
        [$order, $lineId] = regenerateBrowserCappedOrder();

        visit('/orders/'.$order->id)
            ->resize(375, 812)
            ->assertNoJavaScriptErrors()
            ->click('@record-refund')
            ->fill('@refund-quantity-'.$lineId, '5')
            ->assertVisible('@refund-limit')
            ->assertVisible('@refund-exceeds-cap')
            ->assertScript('document.documentElement.scrollWidth <= document.documentElement.clientWidth', true)
            ->assertScript("(() => { const modal = document.querySelector('[data-test=\"refund-modal\"]'); return modal.scrollWidth <= modal.clientWidth; })()", true)
            ->assertScript("(() => { const box = document.querySelector('[data-test=\"refund-limit\"]').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; })()", true)
            ->assertNoJavaScriptErrors();

        expect(Correcting::line($order)->refunded_quantity)->toBe(0);
    }, 250);
});

test('the refund limit block and its warning are readable in dark mode (B-4)', function () {
    retry(3, function () {
        [$order, $lineId] = regenerateBrowserCappedOrder();

        visit('/orders/'.$order->id)
            ->inDarkMode()
            ->assertNoJavaScriptErrors()
            ->click('@record-refund')
            ->fill('@refund-quantity-'.$lineId, '5')
            ->assertVisible('@refund-exceeds-cap')
            ->assertScript(regenerateBrowserContrastScript(['refund-limit', 'refund-exceeds-cap']), true)
            ->assertNoJavaScriptErrors();

        expect(Correcting::line($order)->refunded_quantity)->toBe(0);
    }, 250);
});
