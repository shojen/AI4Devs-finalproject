<?php

// Story 0085: the "Mark as paid" control on the orders list and the order detail, driven in a real
// browser. SELECTOR STRATEGY: data-test hooks only -- the label "Mark as paid" is both the row button and
// the dialog title/confirm label, so text selectors are ambiguous. Each journey asserts the IN-PLACE state
// first (the toast is the most flake-prone assertion, so it comes last) and follows every DOM assertion
// with a server-side check. Multi-step flows are wrapped in retry(3, ..., 250), this repo's mitigation for
// the click -> Livewire round trip occasionally exceeding the fixed 5000ms Playwright ceiling; preconditions
// are rebuilt inside the closure so a retry starts from a clean state. Never networkidle.

use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderPayment;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\StoreLanguageSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    // Story 0106a: the shortcut issues an invoice and collects it, so the arrangement has complete issuer
    // settings and the default store language, and the actor holds orders.edit + invoices.collect +
    // invoices.create (plus orders.refund, so the refund control is offered once the order is paid).
    $this->seed(StoreLanguageSeeder::class);
    Invoicing::defaultStoreLanguage('en');
    Invoicing::settings();
    $this->actingAs(MarkAsPaidUi::actor(['orders.view', 'orders.edit', 'orders.refund', 'invoices.collect', 'invoices.create']));
});

/**
 * Clear the previous attempt's orders, payments and invoices (a retry re-runs the arrangement; invoices
 * restrict deleting their order, so they go first).
 */
function markPaidBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    OrderPayment::query()->delete();
    Order::query()->delete();
}

/**
 * A pending-payment order whose single untaxed line makes `total` the amount due, with the billing data an
 * invoice needs.
 */
function markPaidBrowserOrder(string $number, string $amount, string $createdAt): Order
{
    return Invoicing::order([['Browser item', 'BRW-1', 1, $amount]], null, '0.00', ['order_number' => $number, 'created_at' => $createdAt]);
}

/**
 * Three pending-payment orders, oldest first: the list renders C, B, A, so B is the SECOND row.
 *
 * @return array{0: Order, 1: Order, 2: Order}
 */
function markPaidBrowserThreeOrders(): array
{
    return [
        markPaidBrowserOrder('ORD-AAA-111', '11.11', '2026-03-01 09:00:00'),
        markPaidBrowserOrder('ORD-BBB-222', '22.22', '2026-03-02 09:00:00'),
        markPaidBrowserOrder('ORD-CCC-333', '33.33', '2026-03-03 09:00:00'),
    ];
}

test('the list dialog names the clicked row, and Escape closes it without paying anything', function () {
    retry(3, function () {
        markPaidBrowserReset();
        [$a, $b, $c] = markPaidBrowserThreeOrders();

        visit('/orders')
            ->assertNoJavaScriptErrors()
            ->click('@mark-as-paid-'.$b->id)
            ->assertVisible('@confirm-dialog-mark-as-paid')
            ->assertSeeIn('@confirm-dialog-mark-as-paid', 'ORD-BBB-222')
            ->assertSeeIn('@confirm-dialog-mark-as-paid', __('orders.payment.dialog_amount_due'))
            ->assertSeeIn('@confirm-dialog-mark-as-paid', '€ 22.22')
            ->assertSeeIn('@confirm-dialog-mark-as-paid', __('orders.payment.dialog_issue_notice'))
            ->keys('@confirm-dialog-mark-as-paid-dismiss', 'Escape')
            ->assertMissing('@confirm-dialog-mark-as-paid')
            ->assertNoJavaScriptErrors();

        foreach ([$a, $b, $c] as $order) {
            expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment);
        }
        expect(OrderPayment::query()->count())->toBe(0);
    }, 250);
});

test('confirming on the list flips only that row to paid in place', function () {
    retry(3, function () {
        markPaidBrowserReset();
        [$a, $b, $c] = markPaidBrowserThreeOrders();

        $page = visit('/orders')->assertNoJavaScriptErrors();
        // A marker that a full page load would wipe: proves the row flipped in place.
        $page->script('window.__markPaidNoReload = true');

        $page
            ->click('@mark-as-paid-'.$b->id)
            ->assertVisible('@confirm-dialog-mark-as-paid')
            ->click('@confirm-dialog-mark-as-paid-confirm')
            ->assertMissing('@mark-as-paid-'.$b->id)
            ->assertMissing('@confirm-dialog-mark-as-paid')
            ->assertVisible('@mark-as-paid-'.$a->id)
            ->assertVisible('@mark-as-paid-'.$c->id)
            ->assertSeeIn('@order-row-'.$b->id, __('orders.payment_statuses.paid'))
            ->assertSee(__('orders.payment.marked', ['number' => 'ORD-BBB-222']))
            ->assertNoJavaScriptErrors();

        expect($page->script('window.__markPaidNoReload === true'))->toBeTrue();
        expect($b->fresh()->payment_status)->toBe(PaymentStatus::Paid)
            ->and($a->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
            ->and($c->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
            ->and($b->fresh()->collected_amount)->toBe('22.22')
            ->and(Invoice::query()->where('order_id', $b->id)->count())->toBe(1)
            ->and(Invoice::query()->where('order_id', '!=', $b->id)->count())->toBe(0);
    }, 250);
});

test('confirming on the detail shows the payment info and the refund control without navigating', function () {
    retry(3, function () {
        markPaidBrowserReset();
        $order = markPaidBrowserOrder('ORD-DET-444', '50.00', '2026-03-04 09:00:00');

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->assertMissing('@payment-info')
            ->assertMissing('@record-refund')
            ->click('@mark-as-paid')
            ->assertVisible('@confirm-dialog-mark-as-paid')
            ->assertSeeIn('@confirm-dialog-mark-as-paid', __('orders.payment.dialog_amount_due'))
            ->assertSeeIn('@confirm-dialog-mark-as-paid', '€ 50.00')
            ->click('@confirm-dialog-mark-as-paid-confirm')
            ->assertVisible('@payment-info')
            ->assertVisible('@record-refund')
            ->assertMissing('@mark-as-paid')
            ->assertPathIs('/orders/'.$order->id)
            ->assertSee(__('orders.payment.marked', ['number' => 'ORD-DET-444']))
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
            ->and($order->fresh()->collected_amount)->toBe('50.00')
            ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);
    }, 250);
});

test('confirming on a stale page shows the already-paid message instead of an error page', function () {
    retry(3, function () {
        markPaidBrowserReset();
        $order = markPaidBrowserOrder('ORD-STALE-555', '50.00', '2026-03-04 09:00:00');

        $page = visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors();

        // The dialog opens while the order is still pending; someone else then marks it paid.
        $page->click('@mark-as-paid')
            ->assertVisible('@confirm-dialog-mark-as-paid');
        $order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

        $page
            ->click('@confirm-dialog-mark-as-paid-confirm')
            ->assertSee(__('orders.payment.already_paid'))
            ->assertMissing('@confirm-dialog-mark-as-paid')
            // The modal's @close fires a second request after the refusal; the message must survive it.
            ->wait(1)
            ->assertSee(__('orders.payment.already_paid'))
            ->assertPathIs('/orders/'.$order->id)
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
            ->and(OrderPayment::query()->where('order_id', $order->id)->count())->toBe(0);
    }, 250);
});

test('cancelling the dialog on the detail closes it without paying the order', function () {
    retry(3, function () {
        markPaidBrowserReset();
        $order = markPaidBrowserOrder('ORD-CANCEL-666', '50.00', '2026-03-04 09:00:00');

        visit('/orders/'.$order->id)
            ->assertNoJavaScriptErrors()
            ->click('@mark-as-paid')
            ->assertVisible('@confirm-dialog-mark-as-paid')
            ->click('@confirm-dialog-mark-as-paid-dismiss')
            ->assertMissing('@confirm-dialog-mark-as-paid')
            ->assertVisible('@mark-as-paid')
            ->assertNoJavaScriptErrors();

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::PendingPayment)
            ->and(OrderPayment::query()->count())->toBe(0);
    }, 250);
});
