<?php

// Story 0110 (R-1) -- App\Actions\Invoices\ListInvoices, the pure read behind the Billing list.
// Phase 3 red step: the class does not exist yet. Authorization (R-2) lives in
// ListInvoicesAuthorizationTest, the rules (R-4) in InvoiceFilterValidationTest.

use App\Actions\Invoices\ListInvoices;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\Support\Dashboard\DomainQueryLog;
use Tests\Support\Invoices\BillingList;

beforeEach(function () {
    BillingList::prepare();
    BillingList::actor(['invoices.view']);
});

/**
 * The rows of a page as plain arrays.
 *
 * @param  array<string, mixed>  $filters
 * @return list<array<string, mixed>>
 */
function listInvoicesRows(array $filters = [], int $perPage = 25): array
{
    return array_values(app(ListInvoices::class)($filters, $perPage)->items());
}

/**
 * The invoice numbers a set of filters lists, in order.
 *
 * @param  array<string, mixed>  $filters
 * @return list<string>
 */
function listInvoicesNumbers(array $filters = []): array
{
    return array_column(listInvoicesRows($filters), 'number');
}

test('a row carries exactly the documented keys and no delivery data', function () {
    $order = Order::factory()->create();
    $invoice = BillingList::standard(['issued_at' => '2026-03-10 10:00:00'], $order);

    $rows = listInvoicesRows();

    expect($rows)->toHaveCount(1)
        ->and(array_keys($rows[0]))->toEqualCanonicalizing([
            'id', 'number', 'type', 'issuedAt', 'orderId', 'orderNumber', 'recipientName', 'total', 'remaining', 'state', 'collected',
        ])
        ->and($rows[0]['id'])->toBe($invoice->id)
        ->and($rows[0]['number'])->toBe($invoice->number)
        ->and($rows[0]['type'])->toBe(InvoiceType::Standard)
        ->and($rows[0]['issuedAt'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($rows[0]['issuedAt']->format('Y-m-d H:i:s'))->toBe('2026-03-10 10:00:00')
        ->and($rows[0]['orderId'])->toBe($order->id)
        ->and($rows[0]['total'])->toBe('121.00')
        ->and($rows[0]['remaining'])->toBe('121.00')
        ->and($rows[0]['state'])->toBe('live')
        ->and($rows[0]['collected'])->toBeFalse();
});

test('invoices are listed newest first, ties broken by id descending', function () {
    $oldest = BillingList::standard(['issued_at' => '2026-01-01 09:00:00']);
    $tieFirst = BillingList::standard(['issued_at' => '2026-02-01 09:00:00']);
    $tieSecond = BillingList::standard(['issued_at' => '2026-02-01 09:00:00']);
    $newest = BillingList::standard(['issued_at' => '2026-03-01 09:00:00']);

    expect(array_column(listInvoicesRows(), 'id'))->toBe([$newest->id, $tieSecond->id, $tieFirst->id, $oldest->id]);
});

test('order number and recipient name come from the invoice snapshot, not from the live order or customer', function () {
    $order = Order::factory()->create();
    $invoice = BillingList::standard(['order_number' => 'SNAP-0001', 'recipient_name' => 'Snapshot Name'], $order);
    $invoice->order->customer->forceFill(['name' => 'Renamed Customer'])->save();
    $order->forceFill(['order_number' => 'CHANGED-9999'])->save();

    $row = listInvoicesRows()[0];

    expect($row['orderNumber'])->toBe('SNAP-0001')
        ->and($row['recipientName'])->toBe('Snapshot Name');
});

test('state is live, voided or corrective', function () {
    $live = BillingList::standard();
    $voided = BillingList::standard(['voided_at' => now()]);
    $corrective = BillingList::corrective($live);

    $states = collect(listInvoicesRows())->pluck('state', 'id');

    expect($states[$live->id])->toBe('live')
        ->and($states[$voided->id])->toBe('voided')
        ->and($states[$corrective->id])->toBe('corrective');
});

test('a standard invoice shows its own collected state', function () {
    $collected = Invoice::factory()->collected()->create();
    $open = BillingList::standard();

    $rows = collect(listInvoicesRows())->keyBy('id');

    expect($rows[$collected->id]['collected'])->toBeTrue()
        ->and($rows[$open->id]['collected'])->toBeFalse();
});

test('a corrective takes the collected state of the invoice it corrects and its remaining is 0.00', function (bool $corrected) {
    $of = $corrected ? Invoice::factory()->collected()->create() : BillingList::standard();
    $corrective = BillingList::corrective($of, ['total' => '-50.00']);

    $row = collect(listInvoicesRows())->firstWhere('id', $corrective->id);

    expect($row['collected'])->toBe($corrected)
        ->and($row['remaining'])->toBe('0.00')
        ->and($row['total'])->toBe('-50.00')
        ->and($row['type'])->toBe(InvoiceType::Corrective);
})->with([
    'corrected invoice collected' => [true],
    'corrected invoice not collected' => [false],
]);

test('the remaining of a standard invoice is its total after every corrective that names it', function () {
    $of = BillingList::standard(['total' => '121.00', 'subtotal' => '100.00', 'tax_amount' => '21.00']);
    BillingList::corrective($of, ['total' => '-30.00', 'subtotal' => '-30.00', 'tax_amount' => '0.00']);
    BillingList::corrective($of, ['total' => '-20.00', 'subtotal' => '-20.00', 'tax_amount' => '0.00']);
    $other = BillingList::standard(['total' => '10.00']);

    $rows = collect(listInvoicesRows())->keyBy('id');

    expect($rows[$of->id]['remaining'])->toBe('71.00')
        ->and($rows[$other->id]['remaining'])->toBe('10.00');
});

test('the state filter lists standard invoices only, never correctives', function () {
    $live = BillingList::standard(['number' => 'LIVE-1']);
    $voided = BillingList::standard(['number' => 'VOID-1', 'voided_at' => now()]);
    BillingList::corrective($live, ['number' => 'CORR-1']);

    expect(listInvoicesNumbers(['state' => 'live']))->toBe(['LIVE-1'])
        ->and(listInvoicesNumbers(['state' => 'voided']))->toBe(['VOID-1']);
});

test('the issue-date range is inclusive for the user on both ends', function () {
    BillingList::standard(['number' => 'BEFORE', 'issued_at' => '2026-02-28 23:59:59']);
    BillingList::standard(['number' => 'FIRST', 'issued_at' => '2026-03-01 00:00:00']);
    BillingList::standard(['number' => 'LAST', 'issued_at' => '2026-03-31 23:59:59']);
    BillingList::standard(['number' => 'AFTER', 'issued_at' => '2026-04-01 00:00:00']);

    expect(listInvoicesNumbers(['issued_from' => '2026-03-01', 'issued_to' => '2026-03-31']))->toBe(['LAST', 'FIRST'])
        ->and(listInvoicesNumbers(['issued_to' => '2026-03-01']))->toBe(['FIRST', 'BEFORE'])
        ->and(listInvoicesNumbers(['issued_from' => '2026-03-31']))->toBe(['AFTER', 'LAST']);
});

test('search matches the number prefix, the order number and the recipient name', function () {
    BillingList::standard(['number' => 'ABC-0001', 'order_number' => 'ORD-111', 'recipient_name' => 'Ana Lopez']);
    BillingList::standard(['number' => 'XYZ-ABC-2', 'order_number' => 'ORD-222', 'recipient_name' => 'Bruno Diaz']);

    expect(listInvoicesNumbers(['search' => 'ABC']))->toBe(['ABC-0001'])
        ->and(listInvoicesNumbers(['search' => 'ORD-222']))->toBe(['XYZ-ABC-2'])
        ->and(listInvoicesNumbers(['search' => 'Diaz']))->toBe(['XYZ-ABC-2'])
        ->and(listInvoicesNumbers(['search' => 'nomatch']))->toBe([]);
});

test('search treats percent, underscore and backslash literally', function (string $needle, string $matching, string $other) {
    BillingList::standard(['number' => 'LIT-1', 'recipient_name' => $matching]);
    BillingList::standard(['number' => 'LIT-2', 'recipient_name' => $other]);

    expect(listInvoicesNumbers(['search' => $needle]))->toBe(['LIT-1']);
})->with([
    'percent' => ['50%', 'Offer 50% off', 'Offer 500 off'],
    'underscore' => ['a_b', 'Mr a_b', 'Mr axb'],
    'backslash' => ['a\\b', 'Mr a\\b', 'Mr ab'],
]);

test('a page of any size and mix of kinds runs exactly three statements over the invoicing tables', function (int $rows) {
    $orders = Order::factory()->count(5)->create();
    $standards = collect();

    for ($i = 0; $i < $rows; $i++) {
        $order = $orders[$i % 5];

        if ($i % 4 === 3 && $standards->isNotEmpty()) {
            BillingList::corrective($standards->random());
        } elseif ($i % 4 === 2) {
            $standards->push(Invoice::factory()->forOrder($order)->voided()->create());
        } elseif ($i % 4 === 1) {
            $standards->push(Invoice::factory()->forOrder($order)->collected()->create());
        } else {
            $standards->push(BillingList::standard([], $order));
        }
    }

    $count = 0;
    $statements = DomainQueryLog::statements(function () use (&$count, $rows): void {
        $count = count(app(ListInvoices::class)([], $rows)->items());
    }, DomainQueryLog::INVOICING_TABLES);

    expect($count)->toBe($rows)
        ->and($statements)->toBe(3);
})->with([25, 100]);

test('an empty result runs the count only', function () {
    $statements = DomainQueryLog::statements(fn () => app(ListInvoices::class)([], 25)->items(), DomainQueryLog::INVOICING_TABLES);

    expect($statements)->toBe(1);
});

test('the paginator reports the filtered total and the page size', function () {
    Collection::times(7, fn () => BillingList::standard());
    BillingList::standard(['voided_at' => now()]);

    $page = app(ListInvoices::class)(['state' => 'live'], 3);

    expect($page->total())->toBe(7)
        ->and($page->perPage())->toBe(3)
        ->and($page->items())->toHaveCount(3);
});
