<?php

// Story 0110 (T-1, T-8, T-9, T-10, T-23) -- what App\Livewire\Invoices\Index renders. Phase 3 red step:
// the component, its view and the `invoices.index` route do not exist yet. Probes work on RENDERED html by
// data-test hook; every actor is a non-Super-Admin.

use App\Livewire\Invoices\Index;
use App\Models\Invoice;
use App\Models\Order;
use Livewire\Livewire;
use Tests\Support\Dashboard\DomainQueryLog;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    BillingList::prepare();
});

// ---------------------------------------------------------------------------------------------
// T-1 columns, order, red corrective, snapshot name, page size
// ---------------------------------------------------------------------------------------------

test('standard, corrective and voided rows print their columns, newest first (T-1)', function () {
    $standard = BillingList::standard([
        'number' => 'FT-STD-1', 'order_number' => 'ORD-1001', 'recipient_name' => 'Ana Lopez',
        'issued_at' => '2026-03-10 10:00:00', 'total' => '121.00',
    ]);
    $voided = BillingList::standard([
        'number' => 'FT-VOID-1', 'order_number' => 'ORD-1002', 'recipient_name' => 'Bruno Diaz',
        'issued_at' => '2026-03-05 10:00:00', 'voided_at' => now(), 'total' => '50.00',
    ]);
    $corrective = BillingList::corrective($standard, [
        'number' => 'RT-COR-1', 'recipient_name' => 'Ana Lopez', 'issued_at' => '2026-03-12 10:00:00', 'total' => '-121.00',
    ]);
    BillingList::actor(['invoices.view', 'orders.view']);

    $html = Livewire::test(Index::class)->assertOk()->html();

    $standardRow = BillingList::row($html, $standard->id);
    $voidedRow = BillingList::row($html, $voided->id);
    $correctiveRow = BillingList::row($html, $corrective->id);

    expect($standardRow)->toContain('FT-STD-1')
        ->toContain('10/03/2026')
        ->toContain('ORD-1001')
        ->toContain('Ana Lopez')
        ->toContain('121.00')
        ->not->toContain('text-red-600');
    expect($voidedRow)->toContain('FT-VOID-1')->toContain('05/03/2026')->toContain(e(__('invoices.badges.voided')));
    expect($correctiveRow)->toContain('RT-COR-1')
        ->toContain('12/03/2026')
        ->toContain('-121.00')
        ->toContain('text-red-600')
        ->toContain(e(__('invoices.badges.corrective')))
        ->not->toContain(e(__('invoices.badges.voided')));
    expect(BillingList::has($html, 'invoice-number-'.$standard->id))->toBeTrue()
        ->and(BillingList::has($html, 'invoice-row-actions-slot-'.$standard->id))->toBeTrue()
        ->and(strpos($html, 'FT-STD-1'))->toBeLessThan(strpos($html, 'FT-VOID-1'))
        ->and(strpos($html, 'RT-COR-1'))->toBeLessThan(strpos($html, 'FT-STD-1'));
});

test('the customer column shows the frozen recipient name after the customer is renamed (T-1)', function () {
    $order = Order::factory()->create();
    $invoice = BillingList::standard(['recipient_name' => 'Frozen Name'], $order);
    $order->customer->forceFill(['name' => 'Renamed Live Customer'])->save();
    BillingList::actor();

    $html = Livewire::test(Index::class)->html();

    expect(BillingList::row($html, $invoice->id))->toContain('Frozen Name')->not->toContain('Renamed Live Customer');
});

test('a page lists 25 invoices (T-1)', function () {
    $order = Order::factory()->create();

    for ($i = 0; $i < 30; $i++) {
        BillingList::standard([], $order);
    }

    BillingList::actor();
    $component = Livewire::test(Index::class);

    expect(BillingList::ids($component))->toHaveCount(25)
        ->and($component->instance()->invoices->total())->toBe(30);
});

// ---------------------------------------------------------------------------------------------
// T-8 statement budget
// ---------------------------------------------------------------------------------------------

test('rendering 25 rows of mixed kinds and deliveries runs at most seven statements over the invoicing tables (T-8)', function () {
    $orders = collect(range(1, 5))->map(fn (): Order => Invoicing::thousandOrder());
    $standards = collect();

    for ($i = 0; $i < 25; $i++) {
        $order = $orders[$i % 5];

        if ($i % 5 === 4 && $standards->isNotEmpty()) {
            Delivering::corrective($standards->last());

            continue;
        }

        $invoice = $i % 5 === 3
            ? Invoice::factory()->forOrder($order)->voided()->create(['number' => 'V-'.$i])
            : Delivering::invoice($order);
        $standards->push($invoice);

        if ($i % 3 === 0) {
            Delivering::deliver($invoice, $i % 2 === 0 ? 'sent' : 'failed');
        }
    }

    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);

    $statements = DomainQueryLog::statements(fn () => Livewire::test(Index::class)->html(), DomainQueryLog::INVOICING_TABLES);

    expect($statements)->toBeLessThanOrEqual(7);
});

// ---------------------------------------------------------------------------------------------
// T-9 permissions
// ---------------------------------------------------------------------------------------------

test('row actions follow the permissions: download always, send only with invoices.send, the order link only with orders.view (T-9)', function (array $permissions, bool $canSend, bool $canViewOrder) {
    $order = Invoicing::thousandOrder();
    $sendable = Delivering::invoice($order);
    $blockedOrder = Invoicing::thousandOrder(['invoice_out_of_date_at' => now()]);
    $blocked = Delivering::invoice($blockedOrder);
    BillingList::actor($permissions);

    $html = Livewire::test(Index::class)->html();
    $sendableRow = BillingList::row($html, $sendable->id);
    $blockedRow = BillingList::row($html, $blocked->id);

    foreach ([$sendable, $blocked] as $invoice) {
        $tag = OrdersUi::tag($html, 'download-invoice-'.$invoice->id);
        expect($tag)->not->toBeNull()
            ->and($tag)->toContain(route('invoices.download', $invoice->id))
            ->and($tag)->toContain('target="_blank"');
    }

    if ($canSend) {
        expect(OrdersUi::enabled($html, 'send-invoice-'.$sendable->id))->toBeTrue()
            ->and($sendableRow)->toContain(e(__('invoices.panel.send')))
            ->and(OrdersUi::disabled($html, 'send-invoice-'.$blocked->id))->toBeTrue()
            ->and($blockedRow)->toContain(e(__('invoices.errors.out_of_date')));
    } else {
        expect($html)->not->toContain('data-test="send-invoice-'.$sendable->id.'"')
            ->and($html)->not->toContain('data-test="send-invoice-'.$blocked->id.'"')
            ->and($html)->not->toContain('data-test="send-invoice-dialog"');
    }

    $link = route('orders.show', $order);
    expect(str_contains($sendableRow, 'href="'.$link.'"'))->toBe($canViewOrder);
    expect($sendableRow)->toContain($sendable->order_number);
    expect($html)->not->toContain('create-invoice');
})->with([
    'view' => [['invoices.view', 'orders.view'], false, true],
    'view and send' => [['invoices.view', 'invoices.send', 'orders.view'], true, true],
    'view and send without orders.view' => [['invoices.view', 'invoices.send'], true, false],
]);

test('the send button reads resend once an invoice was sent and send again after only failed deliveries (T-9)', function () {
    $sent = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($sent, 'sent');
    $failed = Delivering::invoice(Invoicing::thousandOrder());
    Delivering::deliver($failed, 'failed');
    $never = Delivering::invoice(Invoicing::thousandOrder());
    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);

    $html = Livewire::test(Index::class)->html();

    expect(BillingList::row($html, $sent->id))->toContain(e(__('invoices.panel.resend')))
        ->and(BillingList::row($html, $failed->id))->toContain(e(__('invoices.panel.send')))->not->toContain(e(__('invoices.panel.resend')))
        ->and(BillingList::row($html, $never->id))->toContain(e(__('invoices.panel.send')))->not->toContain(e(__('invoices.panel.resend')));
});

test('voided and corrective rows still offer download, and a corrective offers send (T-9)', function () {
    $order = Invoicing::thousandOrder();
    $original = Delivering::invoice($order);
    $voided = Delivering::invoice(Invoicing::thousandOrder(), ['voided_at' => now()]);
    $corrective = Delivering::corrective($original);
    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);

    $html = Livewire::test(Index::class)->html();

    expect(OrdersUi::present($html, 'download-invoice-'.$voided->id))->toBeTrue()
        ->and(OrdersUi::present($html, 'download-invoice-'.$corrective->id))->toBeTrue()
        ->and(OrdersUi::present($html, 'send-invoice-'.$corrective->id))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// T-10 empty states
// ---------------------------------------------------------------------------------------------

test('an empty store says so and offers no create button (T-10)', function () {
    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);

    $html = Livewire::test(Index::class)->html();

    expect(BillingList::has($html, 'invoices-empty'))->toBeTrue()
        ->and($html)->toContain(e(__('invoices.panel.empty')))
        ->and(BillingList::has($html, 'invoices-no-results'))->toBeFalse()
        ->and($html)->not->toContain('create-invoice');
});

test('a filter with no match shows the no-results state with a clear-filters control (T-10)', function () {
    BillingList::standard(['number' => 'FT-0001']);
    BillingList::actor();

    $html = Livewire::test(Index::class)->set('search', 'text no invoice contains')->html();

    expect(BillingList::has($html, 'invoices-no-results'))->toBeTrue()
        ->and(BillingList::has($html, 'clear-filters'))->toBeTrue()
        ->and(BillingList::has($html, 'invoices-empty'))->toBeFalse()
        ->and($html)->not->toContain('create-invoice');
});

// ---------------------------------------------------------------------------------------------
// T-23 escaping
// ---------------------------------------------------------------------------------------------

test('an invoice number and a customer name containing markup print escaped (T-23)', function () {
    $invoice = BillingList::standard(['number' => 'FT-<b>1</b>', 'recipient_name' => 'Ana <b>Bold</b> Lopez', 'order_number' => 'ORD-<i>9</i>']);
    BillingList::actor();

    $html = Livewire::test(Index::class)->html();
    $row = BillingList::row($html, $invoice->id);

    expect($row)->toContain('FT-&lt;b&gt;1&lt;/b&gt;')
        ->toContain('Ana &lt;b&gt;Bold&lt;/b&gt; Lopez')
        ->toContain('ORD-&lt;i&gt;9&lt;/i&gt;')
        ->not->toContain('<b>')
        ->not->toContain('<i>9');
});
