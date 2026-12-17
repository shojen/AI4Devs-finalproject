<?php

// Story 0109a -- DescribeOrderInvoicing's own contract: the shape and figures of `__invoke` (D-1), the send
// mode rule (D-3), the sanitised failure reason (D-6) and the "read side only" promise. The parity with the
// actions, the query budget and the reachability are in the sibling DescribeOrderInvoicing*Test files.

use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Actions\Invoices\SendOrderInvoices;
use App\Enums\InvoiceDeliveryStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\InvoiceSetting;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Describing;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    Describing::prepare();
});

// D-1
it('describes the figures of an order exactly as ComputeOrderInvoiceBalance computes them', function (string $state, array $figures) {
    $order = Describing::scenario($state)['order'];
    $balance = app(ComputeOrderInvoiceBalance::class)($order);

    $described = app(DescribeOrderInvoicing::class)($order)['figures'];

    expect($described)->toBe([
        'total' => (string) $order->total,
        'billable' => $balance['billable'],
        'netInvoiced' => $balance['netInvoiced'],
        'uninvoiced' => $balance['uninvoiced'],
        'collected' => $balance['netCollected'],
        'debt' => $balance['debt'],
        'isLegacy' => $balance['isLegacy'],
    ])->and($described)->toBe($figures);
})->with([
    'no invoice' => ['no invoice, pending', ['total' => '1000.00', 'billable' => '1000.00', 'netInvoiced' => '0.00', 'uninvoiced' => '1000.00', 'collected' => '0.00', 'debt' => '1000.00', 'isLegacy' => false]],
    'legacy paid without an invoice' => ['legacy paid, no invoice', ['total' => '1000.00', 'billable' => '1000.00', 'netInvoiced' => '0.00', 'uninvoiced' => '1000.00', 'collected' => '1000.00', 'debt' => '0.00', 'isLegacy' => true]],
    'one live uncollected invoice' => ['live invoice never sent', ['total' => '1000.00', 'billable' => '1000.00', 'netInvoiced' => '1000.00', 'uninvoiced' => '0.00', 'collected' => '0.00', 'debt' => '1000.00', 'isLegacy' => false]],
    'a voided invoice and its corrective' => ['voided invoice on a billable order', ['total' => '1000.00', 'billable' => '1000.00', 'netInvoiced' => '0.00', 'uninvoiced' => '1000.00', 'collected' => '0.00', 'debt' => '1000.00', 'isLegacy' => false]],
    'a cancelled order' => ['cancelled, no invoice', ['total' => '1000.00', 'billable' => '0.00', 'netInvoiced' => '0.00', 'uninvoiced' => '0.00', 'collected' => '0.00', 'debt' => '0.00', 'isLegacy' => false]],
]);

it('describes 600.00 collected and 400.00 not collected as a debt of 400.00', function () {
    $order = Shortcut::situation(4);

    $figures = app(DescribeOrderInvoicing::class)($order)['figures'];

    expect($figures['collected'])->toBe('600.00')
        ->and($figures['debt'])->toBe('400.00')
        ->and($figures['uninvoiced'])->toBe('0.00')
        ->and($figures['isLegacy'])->toBeFalse();
});

it('returns the documented sections and keys, each of the documented type', function () {
    $order = Describing::order();
    $invoice = Correcting::invoice($order, null, true);
    $delivery = Delivering::deliver($invoice, 'sent', true);

    $described = app(DescribeOrderInvoicing::class)($order->fresh());

    expect(array_keys($described))->toBe(['figures', 'send', 'regenerate', 'markPaid', 'refund', 'cancel', 'invoices'])
        ->and(array_keys($described['figures']))->toBe(['total', 'billable', 'netInvoiced', 'uninvoiced', 'collected', 'debt', 'isLegacy'])
        ->and(array_keys($described['send']))->toBe(['mode', 'reasonKey', 'recipientUsable', 'recipientEmail', 'attachmentCount'])
        ->and(array_keys($described['regenerate']))->toBe(['available', 'reasonKey'])
        ->and(array_keys($described['markPaid']))->toBe(['available', 'reasonKey'])
        ->and(array_keys($described['refund']))->toBe(['stateAllowed', 'reasonKey'])
        ->and(array_keys($described['cancel']))->toBe(['blockedReasonKey'])
        ->and($described['invoices'])->toHaveCount(1);

    $row = $described['invoices'][0];

    expect(array_keys($row))->toBe(['id', 'number', 'type', 'issuedAt', 'total', 'remaining', 'state', 'correctsNumber', 'collected', 'collectedAt', 'collectionType', 'collectionMethodName', 'canSend', 'sendReasonKey', 'canCollect', 'collectReasonKey', 'canUndo', 'undoReasonKey', 'lastDelivery'])
        ->and($row['id'])->toBe($invoice->id)
        ->and($row['number'])->toBe($invoice->number)
        ->and($row['type'])->toBe(InvoiceType::Standard)
        ->and($row['issuedAt'])->toBeInstanceOf(CarbonInterface::class)
        ->and($row['issuedAt']->equalTo($invoice->issued_at))->toBeTrue()
        ->and($row['total'])->toBe('1000.00')
        ->and($row['remaining'])->toBe('1000.00')
        ->and($row['state'])->toBe('live')
        ->and($row['correctsNumber'])->toBeNull()
        ->and($row['collected'])->toBeTrue()
        ->and($row['collectedAt'])->toBeInstanceOf(CarbonInterface::class)
        ->and($row['collectionType'])->toBe(OrderPaymentType::Transfer)
        ->and($row['collectionMethodName'])->toBeString()->not->toBeEmpty()
        ->and($row['lastDelivery'])->toBeArray()
        ->and(array_keys($row['lastDelivery']))->toBe(['status', 'isCopy', 'recipientEmail', 'at', 'failureReason'])
        ->and($row['lastDelivery']['status'])->toBe(InvoiceDeliveryStatus::Sent)
        ->and($row['lastDelivery']['isCopy'])->toBeTrue()
        ->and($row['lastDelivery']['recipientEmail'])->toBe($delivery->recipient_email)
        ->and($row['lastDelivery']['at'])->toBeInstanceOf(CarbonInterface::class)
        ->and($row['lastDelivery']['failureReason'])->toBeNull();
});

it('leaves the collection and delivery fields empty for an uncollected, never sent invoice', function () {
    $order = Describing::order();
    Correcting::invoice($order);

    $row = app(DescribeOrderInvoicing::class)($order->fresh())['invoices'][0];

    expect($row['collected'])->toBeFalse()
        ->and($row['collectedAt'])->toBeNull()
        ->and($row['collectionType'])->toBeNull()
        ->and($row['collectionMethodName'])->toBeNull()
        ->and($row['lastDelivery'])->toBeNull();
});

it('lists the invoices newest first and labels live, voided and corrective ones', function () {
    $order = Describing::order();
    $oldest = Correcting::invoice($order, '300.00');
    $newest = Correcting::invoice($order, '700.00');
    $voided = Collecting::invoice($order, '100.00', false, ['voided_at' => now()->addMinutes(5)]);
    $corrective = Collecting::corrective($voided, '-100.00');

    $rows = collect(app(DescribeOrderInvoicing::class)($order->fresh())['invoices']);
    $byId = $rows->keyBy('id');

    expect($rows)->toHaveCount(4)
        ->and($rows->pluck('id')->all())->toBe(Invoice::query()->where('order_id', $order->id)->orderByDesc('issued_at')->orderByDesc('id')->pluck('id')->all())
        ->and($byId[$newest->id]['state'])->toBe('live')
        ->and($byId[$oldest->id]['state'])->toBe('live')
        ->and($byId[$voided->id]['state'])->toBe('voided')
        ->and($byId[$corrective->id]['state'])->toBe('corrective')
        ->and($byId[$corrective->id]['type'])->toBe(InvoiceType::Corrective)
        ->and($byId[$corrective->id]['correctsNumber'])->toBe($voided->number)
        ->and($byId[$corrective->id]['total'])->toBe('-100.00')
        ->and($byId[$voided->id]['remaining'])->toBe('0.00');
});

it('reports the latest delivery of an invoice, not the first', function () {
    $order = Describing::order();
    $invoice = Correcting::invoice($order);
    $first = Delivering::deliver($invoice, 'failed');
    $first->forceFill(['queued_at' => now()->subHour()])->save();
    Delivering::deliver($invoice, 'sent', true);

    $last = app(DescribeOrderInvoicing::class)($order->fresh())['invoices'][0]['lastDelivery'];

    expect($last['status'])->toBe(InvoiceDeliveryStatus::Sent)
        ->and($last['isCopy'])->toBeTrue()
        ->and($last['failureReason'])->toBeNull();
});

it('gives the recipient e-mail only in the single-order form', function () {
    $order = Describing::order();
    Correcting::invoice($order);
    $describer = app(DescribeOrderInvoicing::class);

    $single = $describer($order->fresh())['send'];
    $batch = $describer->forOrders(collect([$order->fresh()]))[$order->id];

    expect($single['recipientEmail'])->toBe($order->customer->email)
        ->and($single['recipientUsable'])->toBeTrue()
        ->and($batch)->toHaveKeys(['send', 'markPaid'])
        ->and(array_keys($batch['send']))->toBe(['mode', 'reasonKey', 'recipientUsable'])
        ->and(array_keys($batch['markPaid']))->toBe(['available', 'reasonKey']);
});

// D-3
it('derives the send mode, its reason and whether the recipient is usable', function (Closure $build, string $mode, ?string $reasonKey, bool $usable) {
    $order = $build();

    $send = app(DescribeOrderInvoicing::class)($order->fresh())['send'];
    $batch = app(DescribeOrderInvoicing::class)->forOrders(collect([$order->fresh()]))[$order->id]['send'];

    expect($send['mode'])->toBe($mode)
        ->and($send['reasonKey'])->toBe($reasonKey)
        ->and($send['recipientUsable'])->toBe($usable)
        ->and($batch['mode'])->toBe($mode)
        ->and($batch['reasonKey'])->toBe($reasonKey)
        ->and($batch['recipientUsable'])->toBe($usable);
})->with([
    'no live invoice and something uninvoiced' => [fn () => Describing::order(), 'issue_and_send', null, true],
    'an invoice never sent' => [fn () => tap(Describing::order(), fn (Order $order) => Correcting::invoice($order)), 'send', null, true],
    'an invoice with only failed deliveries' => [function (): Order {
        $order = Describing::order();
        Delivering::deliver(Correcting::invoice($order), 'failed');

        return $order;
    }, 'send', null, true],
    'every live invoice already sent' => [function (): Order {
        $order = Describing::order();
        Delivering::deliver(Correcting::invoice($order), 'sent');

        return $order;
    }, 'resend', null, true],
    'every live invoice sent or queued' => [function (): Order {
        $order = Describing::order();
        Delivering::deliver(Correcting::invoice($order, '400.00'), 'sent');
        Delivering::deliver(Correcting::invoice($order, '600.00'), 'queued');

        return $order;
    }, 'resend', null, true],
    'one invoice sent and another never sent' => [function (): Order {
        $order = Describing::order();
        Delivering::deliver(Correcting::invoice($order, '400.00'), 'sent');
        Correcting::invoice($order, '600.00');

        return $order;
    }, 'send', null, true],
    'a sent invoice and an unsent corrective' => [function (): Order {
        $order = Describing::order();
        $invoice = Correcting::invoice($order);
        Delivering::deliver($invoice, 'sent');
        Collecting::corrective($invoice, '-100.00');

        return $order;
    }, 'send', null, true],
    'a sent invoice and a sent corrective' => [function (): Order {
        $order = Describing::order();
        $invoice = Correcting::invoice($order);
        Delivering::deliver($invoice, 'sent');
        Delivering::deliver(Collecting::corrective($invoice, '-100.00'), 'sent');

        return $order;
    }, 'resend', null, true],
    'an unsent corrective after a voided invoice (cancelled order)' => [function (): Order {
        $order = Describing::order(['status' => OrderStatus::Cancelled]);
        $voided = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
        Collecting::corrective($voided, '-1000.00');

        return $order;
    }, 'send', null, true],
    'a sent corrective after a voided invoice (cancelled order)' => [function (): Order {
        $order = Describing::order(['status' => OrderStatus::Cancelled]);
        $voided = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
        Delivering::deliver(Collecting::corrective($voided, '-1000.00'), 'sent');

        return $order;
    }, 'none', 'invoices.errors.cancelled', true],
    'nothing billable left on an order that is not cancelled' => [fn () => Describing::order(['refunded_amount' => '1000.00']), 'none', 'invoices.errors.nothing_to_send', true],
    'an out-of-date order keeps its mode and gives the reason' => [function (): Order {
        $order = Describing::order();
        Correcting::invoice($order);
        $order->forceFill(['invoice_out_of_date_at' => now()])->save();

        return $order;
    }, 'send', 'invoices.errors.out_of_date', true],
    'no invoice and an incomplete issuer' => [function (): Order {
        InvoiceSetting::query()->update(['issuer_tax_id' => '']);

        return Describing::order();
    }, 'issue_and_send', 'invoices.errors.issuer_incomplete', true],
    'a fully sent order whose sends are throttled' => [function (): Order {
        $order = Describing::order();
        Delivering::deliver(Correcting::invoice($order), 'sent');
        Describing::hit($order, 5);

        return $order;
    }, 'resend', 'invoices.errors.send_throttled', true],
    'an unusable customer e-mail' => [function (): Order {
        $order = Describing::order();
        Correcting::invoice($order);
        $order->customer->forceFill(['email' => 'not-an-address'])->save();

        return $order;
    }, 'send', 'invoices.errors.customer_email_unusable', false],
    'a soft-deleted customer' => [function (): Order {
        $order = Describing::order();
        $order->customer->delete();

        return $order;
    }, 'issue_and_send', 'invoices.errors.customer_deleted', false],
    'a customer row that is gone' => [function (): Order {
        $order = Describing::order();
        Describing::removeCustomerRow($order);

        return $order;
    }, 'issue_and_send', 'invoices.errors.customer_missing', false],
]);

it('names the customer address as the recipient only when it is usable', function () {
    $order = Describing::order();
    $describer = app(DescribeOrderInvoicing::class);

    $address = $order->customer->email;
    $usable = $describer($order->fresh())['send'];
    $order->customer->forceFill(['email' => 'not-an-address'])->save();
    $unusable = $describer($order->fresh())['send'];

    expect($usable['recipientUsable'])->toBeTrue()
        ->and($usable['recipientEmail'])->toBe($address)
        ->and($unusable['recipientUsable'])->toBeFalse()
        ->and($unusable['recipientEmail'])->toBeNull();
});

// D-6
it('never puts an e-mail address or a path in the failure reason of a delivery', function () {
    $order = Describing::order();
    $invoice = Correcting::invoice($order);
    $leaks = 'smtp to '.$order->customer->email.' failed in /var/www/html/vendor/mailer.php with password hunter2';
    app()->instance(Dispatcher::class, new class($leaks) implements Dispatcher
    {
        public function __construct(private readonly string $message) {}

        public function send($notifiables, $notification): void
        {
            throw new RuntimeException($this->message);
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            throw new RuntimeException($this->message);
        }
    });

    expect(fn () => app(SendOrderInvoices::class)($order->fresh()))->toThrow(RuntimeException::class);

    $stored = InvoiceDelivery::query()->where('invoice_id', $invoice->id)->sole();
    $reason = app(DescribeOrderInvoicing::class)($order->fresh())['invoices'][0]['lastDelivery'];

    expect($stored->status)->toBe(InvoiceDeliveryStatus::Failed)
        ->and($reason['status'])->toBe(InvoiceDeliveryStatus::Failed)
        ->and($reason['failureReason'])->toBeString()->not->toBeEmpty()
        ->and(mb_strlen($reason['failureReason']))->toBeLessThanOrEqual(500)
        ->and($reason['failureReason'])->not->toContain('@')
        ->and($reason['failureReason'])->not->toContain($order->customer->email)
        ->and($reason['failureReason'])->not->toContain('/')
        ->and($reason['failureReason'])->not->toContain('hunter2');
});

// read side only
it('only reads: none of the three forms writes to the database', function () {
    $order = Describing::order();
    $invoice = Correcting::invoice($order);
    Delivering::deliver($invoice, 'failed');
    $fresh = $order->fresh();
    $describer = app(DescribeOrderInvoicing::class);
    $writes = [];

    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $describer($fresh);
    $describer->forOrders(collect([$fresh]));
    $describer->forInvoices(collect([$invoice->fresh()]));
    $describer->forInvoices([$invoice->id]);

    expect($writes)->toBe([]);
});

it('does not consume a throttle attempt when it reads the state', function () {
    $order = Describing::order();
    Correcting::invoice($order);
    Describing::hit($order, 2);
    $describer = app(DescribeOrderInvoicing::class);

    $describer($order->fresh());
    $describer->forOrders(collect([$order->fresh()]));

    expect(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(2);
});
