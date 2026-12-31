<?php

// Story 0106a (T-1..T-5, T-10, T-13..T-16, T-23, T-28, T-30) -- "Mark as paid" as the invoice shortcut: it issues an invoice
// for whatever is not yet invoiced, collects every live uncollected invoice and lets SyncOrderCollection derive the
// order's payment status, all in one transaction (FD-1..FD-7). The ten starting situations are built by
// Tests\Support\Orders\Shortcut::situation() and listed literally in the `mark_as_paid_situations` dataset.

use App\Actions\Invoices\ApplyInvoiceCollection;
use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Actions\Invoices\ResolveOrderPaymentStatus;
use App\Actions\Invoices\SyncOrderCollection;
use App\Actions\Orders\EveryLineFullyRefunded;
use App\Actions\Orders\ToNumericString;
use App\Enums\InvoiceLineKind;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
    $this->actor = Shortcut::actor();
});

// --- Happy path (T-1..T-5) --------------------------------------------------------------------

test('situation 1: one itemised invoice for the whole amount is issued by the actor and collected with the passed method and type, the order ends Paid and nothing else changes (T-1)', function () {
    $order = Shortcut::situation(1);
    $method = Collecting::method();
    Notification::fake();
    Mail::fake();
    Queue::fake();
    $legacyWrites = 0;
    DB::listen(function ($query) use (&$legacyWrites): void {
        if (preg_match('/^(update|insert into|delete from) `order_payments`/i', $query->sql) === 1) {
            $legacyWrites++;
        }
    });

    Shortcut::run($order, $method, OrderPaymentType::Card);

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $raw = Collecting::row('orders', $order->id);

    expect($invoice->type)->toBe(InvoiceType::Standard)
        ->and($invoice->total)->toBe('1000.00')
        ->and($invoice->issued_by)->toBe($this->actor->id)
        ->and($invoice->collected_by)->toBe($this->actor->id)
        ->and($invoice->collection_payment_method_id)->toBe($method->id)
        ->and(Collecting::row('invoices', $invoice->id)['collection_type'])->toBe('card')
        ->and($invoice->collection_carried_over)->toBeFalse()
        ->and($invoice->lines)->toHaveCount(1)
        ->and($invoice->lines->first()->kind)->toBe(InvoiceLineKind::Item)
        ->and($raw['collected_amount'])->toBe('1000.00')
        ->and($raw['payment_status'])->toBe('paid')
        ->and($raw['status'])->toBe(OrderStatus::Pending->value)
        ->and($legacyWrites)->toBe(0)
        ->and(Shortcut::legacyPayments($order))->toBe(0);

    Notification::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Queue::assertNothingPushed();
    expect(DB::table('invoice_deliveries')->count())->toBe(0);
});

test('situation 2: one concept-line invoice for the remainder is issued and every live invoice ends collected, the order Paid (T-2)', function () {
    $order = Shortcut::situation(2);

    Shortcut::run($order);

    $invoices = Shortcut::invoices($order);
    $issued = collect($invoices)->firstWhere('total', '400.00');

    expect($invoices)->toHaveCount(2)
        ->and(array_map(fn (Invoice $invoice): bool => $invoice->collected_at !== null, $invoices))->toBe([true, true])
        ->and($issued->total)->toBe('400.00')
        ->and($issued->lines)->toHaveCount(1)
        ->and($issued->lines->first()->kind)->toBe(InvoiceLineKind::Adjustment)
        ->and(InvoiceLine::query()->where('invoice_id', $issued->id)->count())->toBe(1)
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->fresh()->collected_amount)->toBe('1000.00');
});

test('situation 3: no invoice is issued (count and sequence unchanged), every invoice is collected and the order ends Paid (T-3)', function () {
    $order = Shortcut::situation(3);
    $counters = Numbering::snapshot();

    Shortcut::run($order);

    $invoices = Shortcut::invoices($order);
    expect($invoices)->toHaveCount(2)
        ->and(array_map(fn (Invoice $invoice): bool => $invoice->collected_at !== null, $invoices))->toBe([true, true])
        ->and(Numbering::snapshot())->toBe($counters)
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->fresh()->collected_amount)->toBe('1000.00');
});

test('situation 4: only the uncollected invoice is collected and the earlier collection keeps its own data (T-4)', function () {
    $order = Shortcut::situation(4);
    [$collected, $open] = Shortcut::invoiceRows($order)[0]['collected_at'] === null
        ? [Shortcut::invoiceRows($order)[1], Shortcut::invoiceRows($order)[0]]
        : [Shortcut::invoiceRows($order)[0], Shortcut::invoiceRows($order)[1]];
    $method = Collecting::method();

    Shortcut::run($order, $method, OrderPaymentType::Card);

    $after = collect(Shortcut::invoiceRows($order))->keyBy('id');

    expect($after->get($collected['id']))->toBe($collected)
        ->and($after->get($open['id'])['collected_at'])->not->toBeNull()
        ->and($after->get($open['id'])['collected_by'])->toBe($this->actor->id)
        ->and($after->get($open['id'])['collection_type'])->toBe('card')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('situation 10: the billable amount is invoiced as one concept line and collected, refunds are untouched and the order ends in the derived refund state, never Paid (T-5)', function () {
    $order = Shortcut::situation(10);
    $refundedBefore = $order->refunded_amount;

    Shortcut::run($order);

    $fresh = $order->fresh();
    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    expect($invoice->total)->toBe('900.00')
        ->and($invoice->lines)->toHaveCount(1)
        ->and($invoice->lines->first()->kind)->toBe(InvoiceLineKind::Adjustment)
        ->and($invoice->collected_by)->toBe($this->actor->id)
        ->and($fresh->refunded_amount)->toBe($refundedBefore)
        ->and($fresh->collected_amount)->toBe('900.00')
        ->and($fresh->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(Shortcut::legacyPayments($order))->toBe(0);
});

test('situation 10 with every line fully refunded and shipping left billable ends Refunded with the shipping collected, never Paid (T-5)', function () {
    $order = Shortcut::situationTenFullyRefunded();

    Shortcut::run($order);

    $fresh = $order->fresh();
    expect(Invoice::query()->where('order_id', $order->id)->sole()->total)->toBe('32.00')
        ->and($fresh->collected_amount)->toBe('32.00')
        ->and($fresh->refunded_amount)->toBe('968.00')
        ->and($fresh->payment_status)->toBe(PaymentStatus::Refunded);
});

test('the situations dataset ends exactly where the story says: settled ones end Paid or in their refund state, refused ones keep their state (T-1..T-5, T-23)', function (int $situation, bool $canMark, bool $needsInvoice, ?string $refusal) {
    $order = Shortcut::situation($situation);
    $before = Collecting::snapshot($order);

    $errors = Collecting::errors(fn () => Shortcut::run($order));

    if ($refusal === null) {
        expect($errors)->toBe([])
            ->and($order->fresh()->payment_status)->toBe($situation === 10 ? PaymentStatus::PartiallyRefunded : PaymentStatus::Paid);

        return;
    }

    expect($errors)->toBe(['payment_status' => [__('orders.payment.'.$refusal)]])
        ->and(Collecting::snapshot($order))->toBe($before);
})->with('mark_as_paid_situations');

// --- Failures roll everything back (T-10, FD-4) ----------------------------------------------

/**
 * Break the issuing in the way the case names and return the validation message the caller should receive.
 */
function shortcutBreak(string $case, Order $order): ?string
{
    switch ($case) {
        case 'issuer incomplete':
            InvoiceSetting::query()->update(['issuer_tax_id' => null]);

            return __('invoices.errors.issuer_incomplete');
        case 'number collision':
            Invoice::factory()->standard()->forOrder(Invoicing::thousandOrder())->create(['number' => 'f2026-00001']);

            return __('invoices.errors.number_collision');
        case 'validation in the collection':
            app()->bind(ApplyInvoiceCollection::class, fn () => new class(app(SyncOrderCollection::class)) extends ApplyInvoiceCollection
            {
                public function __invoke(Order $lockedOrder, array $lockedInvoices, PaymentMethod $method, OrderPaymentType $type, User $actor): void
                {
                    throw ValidationException::withMessages(['amount' => ['collaborator amount message']]);
                }
            });

            return 'collaborator amount message';
        case 'exception between issue and collect':
        case 'exception in the sync':
            app()->bind(ApplyInvoiceCollection::class, fn () => new class(app(SyncOrderCollection::class)) extends ApplyInvoiceCollection
            {
                public function __invoke(Order $lockedOrder, array $lockedInvoices, PaymentMethod $method, OrderPaymentType $type, User $actor): void
                {
                    throw new RuntimeException('boom between issue and collect');
                }
            });

            return null;
    }

    return null;
}

test('a forced failure while issuing or collecting persists nothing, consumes no number and reaches the caller as a validation error on payment_status carrying the collaborator\'s own message (T-10, FD-4)', function (int $situation, string $case) {
    $order = Shortcut::situation($situation);
    $counters = Numbering::snapshot();
    $before = Collecting::snapshot($order);
    $expected = shortcutBreak($case, $order);
    $invoiceCountAfterArrangement = Invoice::query()->count();

    if ($expected === null) {
        expect(fn () => Shortcut::run($order))->toThrow(RuntimeException::class, 'boom between issue and collect');
    } else {
        expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [$expected]]);
    }

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Invoice::query()->count())->toBe($invoiceCountAfterArrangement)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(Shortcut::legacyPayments($order))->toBe(0);
})->with(function () {
    foreach ([1, 2] as $situation) {
        foreach (['issuer incomplete', 'number collision', 'validation in the collection', 'exception between issue and collect'] as $case) {
            yield "situation $situation: $case" => [$situation, $case];
        }
    }
});

test('a failure in the sync after the issue rolls the issued invoice back and propagates unchanged when it is not a validation error (T-10)', function () {
    $order = Shortcut::situation(1);
    $counters = Numbering::snapshot();
    $before = Collecting::snapshot($order);
    app()->bind(SyncOrderCollection::class, fn () => new class(app(ComputeOrderInvoiceBalance::class), app(ResolveOrderPaymentStatus::class), app(EveryLineFullyRefunded::class), app(ToNumericString::class)) extends SyncOrderCollection
    {
        public function __invoke(Order $lockedOrder): void
        {
            throw new RuntimeException('sync exploded');
        }
    });

    expect(fn () => Shortcut::run($order))->toThrow(RuntimeException::class, 'sync exploded');

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters);
});

test('in situation 3 a failure while collecting the second invoice leaves the first one uncollected too (T-10)', function () {
    $order = Shortcut::situation(3);
    $before = Collecting::snapshot($order);
    $failed = false;
    DB::listen(function ($query) use (&$failed): void {
        // Fail the second UPDATE of an invoice row: the first collected invoice must roll back with it.
        static $updates = 0;

        if (str_starts_with(strtolower($query->sql), 'update `invoices`') && ++$updates === 2) {
            $failed = true;

            throw new RuntimeException('second collect failed');
        }
    });

    expect(fn () => Shortcut::run($order))->toThrow(RuntimeException::class, 'second collect failed');

    expect($failed)->toBeTrue()
        ->and(Collecting::snapshot($order))->toBe($before);
});

// --- State changed between the pre-read and the lock (T-13) -----------------------------------

test('a state change between the caller\'s read and the lock is refused with no write at all (T-13)', function (string $change, string $messageKey) {
    $order = Shortcut::situation(1);
    $effects = [
        'cancelled' => fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']),
        'paid elsewhere' => fn () => DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'paid', 'collected_amount' => '1000.00']),
        'debt 0.00' => fn () => DB::table('orders')->where('id', $order->id)->update(['collected_amount' => '1000.00']),
        'refunded' => fn () => DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'partially_refunded', 'refunded_amount' => '100.00']),
    ];
    $hook = Shortcut::interleave($effects[$change]);
    $counters = Numbering::snapshot();

    expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.'.$messageKey)]]);

    expect($hook['fired'])->toBe(1)
        ->and(Shortcut::invoiceRows($order))->toBe([])
        ->and(Numbering::snapshot())->toBe($counters);
})->with([
    'cancelled' => ['cancelled', 'cancelled_blocked'],
    'paid elsewhere' => ['paid elsewhere', 'already_paid'],
    'debt 0.00' => ['debt 0.00', 'already_paid'],
    'refunded' => ['refunded', 'refunded_blocked'],
]);

// --- Permission to issue (T-14) ---------------------------------------------------------------

test('without invoices.create the shortcut is refused before the transaction in situations 1 and 2, logged, with nothing written (T-14)', function (int $situation) {
    Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation($situation);
    $before = Collecting::snapshot($order);
    $counters = Numbering::snapshot();

    $statements = Shortcut::statements(function () use ($order): void {
        expect(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);
    });

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'for update'))))->toBe([]);
})->with([1, 2]);

test('the same actor without invoices.create succeeds in situations 3 and 4, where nothing has to be issued (T-14)', function (int $situation) {
    Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation($situation);
    $invoiceCount = Invoice::query()->where('order_id', $order->id)->count();

    Shortcut::run($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe($invoiceCount);
})->with([3, 4]);

test('a race that makes issuing necessary after the pre-read is refused inside the transaction, logged, and rolls back (T-14)', function () {
    Log::spy();
    $actor = Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation(3);
    $before = Collecting::snapshot($order);
    // The total grows after the caller read the order: under the lock 200.00 is uninvoiced and must be issued.
    $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['total' => '1200.00', 'subtotal' => '1000.00']));

    expect(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === $actor->id
            && $context['ability'] === 'create'
            && $context['target_type'] === 'invoice')
        ->once();

    $after = Collecting::snapshot($order);
    expect($hook['fired'])->toBe(1)
        ->and($after['invoices'])->toBe($before['invoices'])
        ->and(Arr::except($after['order'], ['total', 'subtotal']))->toBe(Arr::except($before['order'], ['total', 'subtotal']));
});

// --- Clock, cents and the year turn (T-15, T-16) ----------------------------------------------

test('collected_at is the server clock, never a client value (T-15)', function () {
    $order = Shortcut::situation(1);
    $this->travelTo(Numbering::at('2026-06-15 10:20:30'));

    Shortcut::run($order);

    expect(Collecting::row('invoices', Invoice::query()->where('order_id', $order->id)->sole()->id)['collected_at'])->toBe('2026-06-15 10:20:30');
});

test('cent boundaries end Paid exactly: 999.99 and 0.01 (T-15)', function (string $amount) {
    $order = Invoicing::order([['Cent boundary', 'CENT-1', 1, $amount]], null)->fresh();

    Shortcut::run($order);

    $fresh = $order->fresh();
    expect($order->total)->toBe($amount)
        ->and($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->collected_amount)->toBe($amount)
        ->and($fresh->debt())->toBe('0.00')
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->total)->toBe($amount);
})->with(['999.99', '0.01']);

test('issuing across a year turn follows the 0101a numbering and issues no extra invoice (T-16)', function () {
    Numbering::arrange(InvoiceType::Standard, 7, 2025);
    $this->travelTo(Numbering::at('2026-01-02 09:00:00'));
    $order = Shortcut::situation(1);

    Shortcut::run($order);

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    expect($invoice->sequence_year)->toBe(2026)
        ->and($invoice->sequence_number)->toBe(1)
        ->and(Numbering::row(InvoiceType::Standard)->last_number)->toBe(1)
        ->and(Numbering::row(InvoiceType::Standard)->last_year)->toBe(2026);
});

// --- Negative cases (T-23, T-28, T-30) --------------------------------------------------------

test('the refused situations raise the matching message on payment_status, write nothing, consume no number, bind a Super Admin and send nothing (T-23, T-28)', function (int $situation, string $refusal, bool $superAdmin) {
    if ($superAdmin) {
        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');
        $this->actingAs($admin);
    }

    $order = Shortcut::situation($situation);
    $before = Collecting::snapshot($order);
    $counters = Numbering::snapshot();
    Notification::fake();
    Mail::fake();

    expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.'.$refusal)]]);

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(Shortcut::legacyPayments($order))->toBe(0);
    Notification::assertNothingSent();
    Mail::assertNothingSent();
})->with(function () {
    foreach ([[5, 'already_paid'], [6, 'already_paid'], [7, 'cancelled_blocked'], [8, 'refunded_blocked'], [9, 'out_of_date']] as [$situation, $refusal]) {
        foreach ([false, true] as $superAdmin) {
            yield "situation $situation ($refusal), ".($superAdmin ? 'Super Admin' : 'manager') => [$situation, $refusal, $superAdmin];
        }
    }
});

test('a stored refund state is refused as refunded-blocked even when nothing is owed, never as already paid (T-23, FD-5)', function (PaymentStatus $state) {
    $order = Invoicing::thousandOrder(['payment_status' => $state, 'refunded_amount' => '100.00', 'collected_amount' => '900.00']);
    Collecting::invoice($order, '900.00', true);

    expect(Collecting::errors(fn () => Shortcut::run($order->fresh())))->toBe(['payment_status' => [__('orders.payment.refunded_blocked')]]);
})->with([PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded]);

test('cancelled beats every other reason, whatever the stored payment state (T-23, B-4)', function (PaymentStatus $state) {
    $order = Invoicing::thousandOrder(['payment_status' => $state, 'status' => OrderStatus::Cancelled]);

    expect(Collecting::errors(fn () => Shortcut::run($order->fresh())))->toBe(['payment_status' => [__('orders.payment.cancelled_blocked')]]);
})->with([PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded]);

test('a pending order with debt 0.00 is refused as already paid, nothing is invoiced (T-13, FD-2)', function () {
    $order = Invoicing::order(overrides: ['collected_amount' => '24.20']);

    expect(Collecting::errors(fn () => Shortcut::run($order->fresh())))->toBe(['payment_status' => [__('orders.payment.already_paid')]])
        ->and(Shortcut::invoiceRows($order))->toBe([]);
});

test('a legacy paid order is still refused as already paid and no invoice is issued (T-30)', function () {
    $order = Shortcut::situation(6);

    expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.already_paid')]])
        ->and(Shortcut::invoiceRows($order))->toBe([]);
});

test('a refused mark raises exactly one error key, payment_status, whatever the collaborator that refused (FD-4)', function (string $case) {
    $order = Shortcut::situation(1);
    shortcutBreak($case, $order);

    expect(array_keys(Collecting::errors(fn () => Shortcut::run($order))))->toBe(['payment_status']);
})->with(['issuer incomplete', 'number collision', 'validation in the collection']);

test('with nothing to invoice and no uncollected invoice under the lock the mark is refused as already paid and nothing changes (S-3)', function () {
    $order = Invoicing::thousandOrder();
    Collecting::invoice($order, '1000.00', true);
    $order = $order->fresh();
    $before = Collecting::snapshot($order);

    expect(Collecting::errors(fn () => Shortcut::run($order)))->toBe(['payment_status' => [__('orders.payment.already_paid')]])
        ->and(Collecting::snapshot($order))->toBe($before);
});
