<?php

// Story 0109b (T-1..T-4, T-11, T-16 and the panel/debt acceptance criteria) -- the invoices panel and the
// debt line of the order detail (App\Livewire\Orders\Show). Phase 3 red step: the `invoicing` computed,
// the `invoices-section` panel, its figures/rows/download link, the `order-debt` line and the
// `invoices.panel|badges` lang keys do not exist yet.
//
// Probes work on RENDERED html by data-test hook; every actor is a non-Super-Admin. Real
// RolePermissionSeeder roles, Notification::fake() and the Pdf fake come from Delivering::prepare().

use App\Enums\OrderPaymentType;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\InvoicesPanel;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    Delivering::prepare();
});

// ---------------------------------------------------------------------------------------------
// T-1 -- rows and figures
// ---------------------------------------------------------------------------------------------

test('the panel lists each invoice with number, type, total, remaining, collection and last delivery (T-1)', function () {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    Delivering::deliver($collected, 'sent');
    Delivering::deliver($open, 'failed');
    InvoicesPanel::actor(['invoices.view']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();
    $rowA = InvoicesPanel::row($html, $collected->id);
    $rowB = InvoicesPanel::row($html, $open->id);
    $describedA = InvoicesPanel::rowOf($component, $collected);
    $describedB = InvoicesPanel::rowOf($component, $open);

    expect(OrdersUi::present($html, 'invoices-section'))->toBeTrue()
        ->and($rowA)->not->toBe('')
        ->and($rowA)->toContain($collected->number)
        ->and($rowA)->toContain(e(__('invoices.badges.standard')))
        ->and($rowA)->toContain('€ 600.00')
        ->and($rowA)->toContain(e(__('invoices.panel.columns.remaining')))
        ->and($rowA)->toContain('€ '.$describedA['remaining'])
        ->and($rowA)->toContain(e(__('invoices.badges.collected')))
        ->and($rowA)->toContain(e($describedA['collectionMethodName']))
        ->and($rowA)->toContain(e(OrderPaymentType::Transfer->label()))
        ->and($rowA)->toContain(e(__('invoices.badges.sent')))
        ->and($rowB)->toContain($open->number)
        ->and($rowB)->toContain('€ 400.00')
        ->and($rowB)->toContain(e(__('invoices.panel.columns.remaining')))
        ->and($rowB)->toContain('€ '.$describedB['remaining'])
        ->and($rowB)->toContain(e(__('invoices.badges.not_collected')))
        ->and($rowB)->toContain(e(__('invoices.badges.failed')));
});

test('the figures block shows exactly the six figures of the describer, one money value each (T-1)', function () {
    [$order] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();
    $figures = InvoicesPanel::invoicing($component)['figures'];

    expect(OrdersUi::present($html, 'invoice-figures'))->toBeTrue()
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-total'))->toBe('€ '.$figures['total'])
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-billable'))->toBe('€ '.$figures['billable'])
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-net-invoiced'))->toBe('€ '.$figures['netInvoiced'])
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-uninvoiced'))->toBe('€ '.$figures['uninvoiced'])
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-collected'))->toBe('€ '.$figures['collected'])
        ->and(MarkAsPaidUi::text($html, 'invoice-figure-debt'))->toBe('€ '.$figures['debt'])
        ->and($figures['collected'])->toBe('600.00')
        ->and($figures['debt'])->toBe('400.00');
});

test('a corrective shows a negative total, its corrected invoice number and no state badge of its own (T-1)', function () {
    $order = Invoicing::thousandOrder();
    $standard = Collecting::invoice($order, '1000.00');
    $corrective = Collecting::corrective($standard, '-400.00');
    InvoicesPanel::actor(['invoices.view']);

    $html = InvoicesPanel::open($order)->html();
    $row = InvoicesPanel::row($html, $corrective->id);

    expect($row)->not->toBe('')
        ->and($row)->toContain($corrective->number)
        ->and($row)->toContain(e(__('invoices.badges.corrective')))
        ->and($row)->toContain('-400.00')
        ->and($row)->toContain($standard->number)
        ->and($row)->toContain(e(__('invoices.panel.follows_corrected')))
        ->and($row)->not->toContain(e(__('invoices.badges.voided')));
});

test('a corrected standard invoice shows what remains after its corrective next to its total (T-1, Phase 5)', function () {
    $order = Invoicing::thousandOrder();
    $standard = Collecting::invoice($order, '1000.00');
    Collecting::corrective($standard, '-400.00');
    InvoicesPanel::actor(['invoices.view']);

    $component = InvoicesPanel::open($order);
    $row = InvoicesPanel::row($component->html(), $standard->id);

    expect(InvoicesPanel::rowOf($component, $standard)['remaining'])->toBe('600.00')
        ->and($row)->toContain('€ 1000.00')
        ->and($row)->toContain(e(__('invoices.panel.columns.remaining')))
        ->and($row)->toContain('€ 600.00');
});

test('a voided standard invoice shows the Voided badge (T-1)', function () {
    $order = Invoicing::thousandOrder();
    $voided = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
    InvoicesPanel::actor(['invoices.view']);

    expect(InvoicesPanel::row(InvoicesPanel::open($order)->html(), $voided->id))->toContain(e(__('invoices.badges.voided')));
});

test('an invoice without any delivery prints the dash instead of a delivery badge (T-1)', function () {
    [$order, , $open] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view']);

    $row = InvoicesPanel::row(InvoicesPanel::open($order)->html(), $open->id);

    expect($row)->toContain('—')
        ->and($row)->not->toContain(e(__('invoices.badges.sent')))
        ->and($row)->not->toContain(e(__('invoices.badges.failed')));
});

// ---------------------------------------------------------------------------------------------
// T-2 -- gating by invoices.view (FD-4)
// ---------------------------------------------------------------------------------------------

test('without invoices.view the page has no panel and discloses no invoice number or invoicing control (T-2)', function (array $permissions) {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    Delivering::deliver($collected, 'sent');
    InvoicesPanel::actor($permissions);

    $html = InvoicesPanel::open($order)->html();

    expect($html)->not->toContain('data-test="invoices-section"')
        ->and($html)->not->toContain('invoice-figure')
        ->and($html)->not->toContain('data-test="invoice-row-')
        ->and($html)->not->toContain('data-test="send-order-invoices"')
        ->and($html)->not->toContain($collected->number)
        ->and($html)->not->toContain($open->number);

    $this->get(route('orders.show', $order))->assertOk()
        ->assertDontSee($collected->number)
        ->assertDontSee($open->number)
        ->assertDontSee('data-test="invoices-section"', false);
})->with([
    'orders.view only' => [[]],
    'every other invoice ability' => [['invoices.send', 'invoices.collect', 'invoices.create']],
]);

// ---------------------------------------------------------------------------------------------
// T-3 -- empty states
// ---------------------------------------------------------------------------------------------

test('an order paid before invoicing existed explains its empty panel, and an order without invoices says there are none (T-3)', function () {
    $legacy = Order::factory()->create(['payment_status' => PaymentStatus::Paid, 'subtotal' => '1000.00', 'total' => '1000.00', 'collected_amount' => '1000.00']);
    $blank = Invoicing::thousandOrder();
    InvoicesPanel::actor(['invoices.view']);

    $legacyHtml = InvoicesPanel::open($legacy)->html();
    $blankHtml = InvoicesPanel::open($blank)->html();

    expect(MarkAsPaidUi::text($legacyHtml, 'invoices-empty'))->toBe(__('invoices.panel.legacy'))
        ->and($legacyHtml)->not->toContain('data-test="invoice-row-')
        ->and(MarkAsPaidUi::text($blankHtml, 'invoices-empty'))->toBe(__('invoices.panel.empty'))
        ->and($blankHtml)->not->toContain(e(__('invoices.panel.legacy')));
});

test('an order with invoices shows no empty state (T-3)', function () {
    [$order] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view']);

    $html = InvoicesPanel::open($order)->html();

    expect($html)->toContain('data-test="invoices-section"')
        ->and($html)->not->toContain('data-test="invoices-empty"');
});

// ---------------------------------------------------------------------------------------------
// T-4 -- the debt line (FD-5)
// ---------------------------------------------------------------------------------------------

test('a partially paid order of 1000 with 600 collected shows its badge and a debt of 400.00 to an orders-only viewer (T-4)', function () {
    $order = Order::factory()->partiallyPaid()->withCollectedAmount('600.00')->create(['subtotal' => '1000.00', 'total' => '1000.00']);
    InvoicesPanel::actor([]);

    $html = InvoicesPanel::open($order)->html();
    $debt = (string) MarkAsPaidUi::text($html, 'order-debt');

    expect($html)->toContain(e(__('orders.payment_statuses.partially_paid')))
        ->and($debt)->toContain(__('orders.debt'))
        ->and($debt)->toContain('€ 400.00')
        ->and($html)->not->toContain('data-test="invoices-section"');
});

test('the debt line sits in the header next to the payment badge, for a viewer of invoices too (T-4)', function () {
    $order = Order::factory()->partiallyPaid()->withCollectedAmount('600.00')->create(['subtotal' => '1000.00', 'total' => '1000.00']);
    InvoicesPanel::actor(['invoices.view']);

    $header = OrdersUi::section(InvoicesPanel::open($order)->html(), 'header-section');

    expect($header)->toContain('data-test="order-payment-badge"')
        ->and($header)->toContain('data-test="order-debt"')
        ->and(strpos($header, 'data-test="order-debt"'))->toBeGreaterThan(strpos($header, 'data-test="order-payment-badge"'));
});

test('a paid order with no debt shows no debt line (T-4)', function () {
    $order = Order::factory()->paidViaInvoice()->create(['subtotal' => '1000.00', 'total' => '1000.00']);
    InvoicesPanel::actor(['invoices.view']);

    expect(InvoicesPanel::open($order)->html())->not->toContain('data-test="order-debt"');
});

// ---------------------------------------------------------------------------------------------
// T-11 -- download link (FD-8)
// ---------------------------------------------------------------------------------------------

test('the download control is a plain link to the PDF route that opens in a new tab, with no Livewire action (T-11)', function () {
    [$order, $collected] = InvoicesPanel::partlyCollected();
    InvoicesPanel::actor(['invoices.view']);

    $tag = OrdersUi::tag(InvoicesPanel::open($order)->html(), 'download-invoice-'.$collected->id);

    expect($tag)->not->toBeNull()
        ->and($tag)->toContain('href="'.route('invoices.download', $collected).'"')
        ->and($tag)->toContain('target="_blank"')
        ->and($tag)->not->toContain('wire:click');
});

test('every invoice of the panel has its own download link, voided and corrective ones included (T-11)', function () {
    $order = Invoicing::thousandOrder();
    $voided = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
    $corrective = Collecting::corrective($voided, '-1000.00');
    InvoicesPanel::actor(['invoices.view']);

    $html = InvoicesPanel::open($order)->html();

    foreach ([$voided, $corrective] as $invoice) {
        expect((string) OrdersUi::tag($html, 'download-invoice-'.$invoice->id))->toContain(route('invoices.download', $invoice));
    }
});

// ---------------------------------------------------------------------------------------------
// T-16 -- recipient e-mails (0109a Phase 4 F-2)
// ---------------------------------------------------------------------------------------------

test('an actor who may view invoices but not send them sees no recipient e-mail anywhere in the page (T-16)', function (array $permissions) {
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    $sent = Delivering::deliver($collected, 'sent');
    $failed = Delivering::deliver($open, 'failed');
    $email = $order->customer->email;
    InvoicesPanel::actor($permissions);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect($sent->recipient_email)->toBe($email)
        ->and($failed->recipient_email)->toBe($email)
        ->and(InvoicesPanel::rowOf($component, $collected)['lastDelivery']['recipientEmail'])->toBe($email)
        ->and($html)->not->toContain($email)
        ->and(InvoicesPanel::row($html, $collected->id))->toContain(e(__('invoices.badges.sent')));

    $this->get(route('orders.show', $order))->assertOk()->assertDontSee($email);
})->with([
    'view only' => [['invoices.view']],
    'view, collect and create' => [['invoices.view', 'invoices.collect', 'invoices.create']],
]);
