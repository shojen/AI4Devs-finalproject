<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\ToNumericString;
use App\Concerns\InvoiceValidationRules;
use App\Enums\InvoiceDeliveryStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\InvoiceSetting;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * What can be done with an order's invoices right now, and why not (story 0109a): the read side of the
 * orders list, the order detail and the billing screens. Read-only and ungated by design: it holds no
 * permission data and reads state the caller may already see (every caller sits behind `orders.view` or
 * `invoices.view`; the view asks the policy for permissions). It is a hint for screens, never a guard:
 * enforcement stays in the actions and no action may call it.
 *
 * RECIPIENTS: the e-mail addresses it returns (`send.recipientEmail`, `invoices.*.lastDelivery.recipientEmail`)
 * are for actors with `invoices.send` only (FD-6, Phase 4 F-2); a screen shown to anyone else must drop them.
 *
 * Constructor-free on purpose; the collaborators are resolved when needed. Every reason key is the exact
 * lang key of the refusal the matching action throws. PARITY RISK: this class mirrors the refusals of
 * `SendOrderInvoices`, `SendInvoice`, `CollectInvoice`, `UndoInvoiceCollection`, `MarkOrderAsPaid`,
 * `RecordRefund`, `CancelOrder` and `RegenerateOrderInvoices`; any later change to one of those refusals
 * must update this class in the same story (the parity test pins it).
 *
 * Three forms: `__invoke` (one order, everything), `forOrders` (the orders list, at most four statements
 * whatever N) and `forInvoices` (invoice rows, at most four statements whatever N). The send throttle is
 * read with one cache read and never written (`ThrottleInvoiceSend::throttledOrderIds`).
 */
class DescribeOrderInvoicing
{
    use InvoiceValidationRules;

    private const ACTIVE_DELIVERY = [InvoiceDeliveryStatus::Queued, InvoiceDeliveryStatus::Sent];

    /**
     * @return array{
     *     figures: array{total: string, billable: string, netInvoiced: string, uninvoiced: string, collected: string, debt: string, isLegacy: bool},
     *     send: array{mode: string, reasonKey: ?string, recipientUsable: bool, recipientEmail: ?string, attachmentCount: int},
     *     regenerate: array{available: bool, reasonKey: ?string},
     *     markPaid: array{available: bool, reasonKey: ?string},
     *     refund: array{stateAllowed: bool, reasonKey: ?string},
     *     cancel: array{blockedReasonKey: ?string},
     *     invoices: list<array{id: string, number: string, type: InvoiceType, issuedAt: CarbonImmutable, total: string, remaining: string, state: string, correctsNumber: ?string, collected: bool, collectedAt: ?CarbonImmutable, collectionType: ?OrderPaymentType, collectionMethodName: ?string, canSend: bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}>
     * }
     */
    public function __invoke(Order $order): array
    {
        $context = $this->context(collect([$order]), true);
        $balance = app(ComputeOrderInvoiceBalance::class)($order);
        $plan = app(PlanRegeneration::class)($order);
        $orderInvoices = ($context['invoices'][(string) $order->getKey()] ?? collect());
        $customer = $context['customers']->get($order->customer_id);
        $send = $this->sendState($order, $orderInvoices, $context['deliveries'], $customer, $context['settings'], $this->isThrottled($order, $context));
        $recipientUsable = $this->recipientRefusalKey($customer) === null;
        $refusal = $this->refundReasonKey($order);

        $rows = [];

        foreach ($orderInvoices as $invoice) {
            $flags = $this->invoiceFlags($invoice, $order, $orderInvoices, $customer, $this->isThrottled($order, $context), ($context['deliveries'][(string) $invoice->getKey()] ?? collect()));
            $remaining = $invoice->type === InvoiceType::Standard
                ? app(ComputeInvoiceRemainder::class)($invoice, $orderInvoices)['total']
                : '0.00';

            $rows[] = [
                'id' => (string) $invoice->getKey(),
                'number' => (string) $invoice->number,
                'type' => $invoice->type,
                'issuedAt' => $invoice->issued_at->toImmutable(),
                'total' => (string) $invoice->total,
                'remaining' => $remaining,
                'state' => $this->invoiceState($invoice),
                'correctsNumber' => $invoice->corrects_invoice_id === null ? null : $orderInvoices->firstWhere('id', $invoice->corrects_invoice_id)?->number,
                'collected' => $invoice->isCollected(),
                'collectedAt' => $invoice->collected_at?->toImmutable(),
                'collectionType' => OrderPaymentType::tryFrom((string) $invoice->collection_type),
                'collectionMethodName' => $invoice->collectionPaymentMethod?->code->label(),
                ...$flags,
            ];
        }

        return [
            'figures' => [
                'total' => (string) $order->total,
                'billable' => $balance['billable'],
                'netInvoiced' => $balance['netInvoiced'],
                'uninvoiced' => $balance['uninvoiced'],
                'collected' => $balance['netCollected'],
                'debt' => $balance['debt'],
                'isLegacy' => $balance['isLegacy'],
            ],
            'send' => [
                'mode' => $send['mode'],
                'reasonKey' => $send['reasonKey'],
                'recipientUsable' => $recipientUsable,
                'recipientEmail' => $recipientUsable ? (string) $customer?->email : null,
                'attachmentCount' => $send['attachmentCount'],
            ],
            'regenerate' => ['available' => $plan['blockedReasonKey'] === null, 'reasonKey' => $plan['blockedReasonKey']],
            'markPaid' => $this->markPaidState($order, $orderInvoices, $customer, $context['settings']),
            'refund' => ['stateAllowed' => $refusal === null, 'reasonKey' => $refusal],
            'cancel' => ['blockedReasonKey' => $this->cancelBlockedReasonKey($orderInvoices)],
            'invoices' => $rows,
        ];
    }

    /**
     * The send and mark-as-paid state of many already-loaded orders, keyed by order id, in at most four
     * statements (invoices, deliveries, customers, invoice settings) plus one cache read.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<string, array{send: array{mode: string, reasonKey: ?string, recipientUsable: bool}, markPaid: array{available: bool, reasonKey: ?string}}>
     */
    public function forOrders(Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        $context = $this->context($orders, false);
        $result = [];

        foreach ($orders as $order) {
            $orderInvoices = ($context['invoices'][(string) $order->getKey()] ?? collect());
            $customer = $context['customers']->get($order->customer_id);
            $send = $this->sendState($order, $orderInvoices, $context['deliveries'], $customer, $context['settings'], $this->isThrottled($order, $context));

            $result[(string) $order->getKey()] = [
                'send' => [
                    'mode' => $send['mode'],
                    'reasonKey' => $send['reasonKey'],
                    'recipientUsable' => $this->recipientRefusalKey($customer) === null,
                ],
                'markPaid' => $this->markPaidState($order, $orderInvoices, $customer, $context['settings']),
            ];
        }

        return $result;
    }

    /**
     * The per-invoice action state of invoices given as models or ids, keyed by invoice id, in at most four
     * statements (the order's invoices, orders, customers, deliveries) plus one cache read.
     *
     * @param  Collection<int, Invoice|string>|list<Invoice|string>  $invoices
     * @return array<string, array{canSend: bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}>
     */
    public function forInvoices(Collection|array $invoices): array
    {
        $ids = collect($invoices)
            ->map(fn (Invoice|string $invoice): string => $invoice instanceof Invoice ? (string) $invoice->getKey() : $invoice)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $siblings = Invoice::query()
            ->whereIn('order_id', fn ($query) => $query->select('order_id')->from('invoices')->whereIn('id', $ids))
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get();
        $siblings = $this->invoicesByOrder($siblings);

        $orders = Order::query()->whereIn('id', array_map('strval', array_keys($siblings)))->get()->keyBy('id');
        $customers = $this->customersOf($orders->values());
        $deliveries = $this->deliveriesOf(array_values($ids));
        $throttled = array_flip(app(ThrottleInvoiceSend::class)->throttledOrderIds(array_map('strval', array_keys($siblings))));
        $result = [];

        foreach ($siblings as $orderId => $orderInvoices) {
            $order = $orders->get($orderId);

            if (! $order instanceof Order) {
                continue;
            }

            foreach ($orderInvoices as $invoice) {
                if (! in_array((string) $invoice->getKey(), $ids, true)) {
                    continue;
                }

                $result[(string) $invoice->getKey()] = $this->invoiceFlags($invoice, $order, $orderInvoices, $customers->get($order->customer_id), isset($throttled[(string) $orderId]), ($deliveries[(string) $invoice->getKey()] ?? collect()));
            }
        }

        return $result;
    }

    /**
     * Read everything the rules need for the orders: their invoices (newest first), the deliveries of
     * those invoices, the customers (soft-deleted ones too), the issuer settings and the throttled orders.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{invoices: array<string, Collection<int, Invoice>>, deliveries: array<string, Collection<int, InvoiceDelivery>>, customers: Collection<string, Customer>, settings: InvoiceSetting, throttled: array<string, int>}
     */
    private function context(Collection $orders, bool $withMethods): array
    {
        $orderIds = $orders->map(fn (Order $order): string => (string) $order->getKey())->values()->all();

        $query = Invoice::query()->whereIn('order_id', $orderIds)->orderByDesc('issued_at')->orderByDesc('id');

        if ($withMethods) {
            $query->with('collectionPaymentMethod');
        }

        $invoices = $query->get();

        return [
            'invoices' => $this->invoicesByOrder($invoices),
            'deliveries' => $this->deliveriesOf(array_values($invoices->map(fn (Invoice $invoice): string => (string) $invoice->getKey())->all())),
            'customers' => $this->customersOf($orders),
            'settings' => InvoiceSetting::query()->find(InvoiceSetting::SINGLETON_ID) ?? InvoiceSetting::defaults(),
            'throttled' => array_flip(app(ThrottleInvoiceSend::class)->throttledOrderIds(array_values($orderIds))),
        ];
    }

    /**
     * @param  array{throttled: array<string, int>}  $context
     */
    private function isThrottled(Order $order, array $context): bool
    {
        return isset($context['throttled'][(string) $order->getKey()]);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return Collection<string, Customer>
     */
    private function customersOf(Collection $orders): Collection
    {
        $ids = $orders->pluck('customer_id')->unique()->values()->all();

        if ($ids === []) {
            return collect();
        }

        return Customer::withTrashed()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * The deliveries of the invoices, newest first, keyed by invoice id.
     *
     * @param  list<string>  $invoiceIds
     * @return array<string, Collection<int, InvoiceDelivery>>
     */
    private function deliveriesOf(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $grouped = [];

        foreach (InvoiceDelivery::query()->whereIn('invoice_id', $invoiceIds)->orderByDesc('queued_at')->orderByDesc('id')->get() as $delivery) {
            $grouped[(string) $delivery->invoice_id][] = $delivery;
        }

        return array_map(fn (array $list): Collection => collect($list), $grouped);
    }

    /**
     * Group invoices by order, keeping their order.
     *
     * @param  EloquentCollection<int, Invoice>  $invoices
     * @return array<string, Collection<int, Invoice>>
     */
    private function invoicesByOrder(EloquentCollection $invoices): array
    {
        $grouped = [];

        foreach ($invoices as $invoice) {
            $grouped[(string) $invoice->order_id][] = $invoice;
        }

        return array_map(fn (array $list): Collection => collect($list), $grouped);
    }

    /**
     * @param  Collection<int, Invoice>  $orderInvoices
     * @param  array<string, Collection<int, InvoiceDelivery>>  $deliveries
     * @return array{mode: string, reasonKey: ?string, attachmentCount: int}
     */
    private function sendState(Order $order, Collection $orderInvoices, array $deliveries, ?Customer $customer, InvoiceSetting $settings, bool $throttled): array
    {
        $liveStandard = $orderInvoices->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->voided_at === null);
        $hasActiveDelivery = fn (Invoice $invoice): bool => ($deliveries[(string) $invoice->getKey()] ?? collect())
            ->contains(fn (InvoiceDelivery $delivery): bool => in_array($delivery->status, self::ACTIVE_DELIVERY, true));

        $unsentCorrectives = $orderInvoices->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Corrective && ! $hasActiveDelivery($invoice));
        $candidates = $liveStandard->concat($unsentCorrectives);

        $uninvoiced = $this->uninvoiced($order, $orderInvoices);
        $willIssue = $liveStandard->isEmpty() && bccomp($uninvoiced, '0.00', 2) > 0;

        if ($willIssue) {
            $mode = 'issue_and_send';
        } elseif ($candidates->isEmpty()) {
            $mode = 'none';
        } elseif ($unsentCorrectives->isNotEmpty() || $liveStandard->contains(fn (Invoice $invoice): bool => ! $hasActiveDelivery($invoice))) {
            $mode = 'send';
        } else {
            $mode = 'resend';
        }

        $attachments = $candidates->count() + ($willIssue ? 1 : 0);

        return [
            'mode' => $mode,
            'reasonKey' => $this->sendReasonKey($order, $liveStandard, $unsentCorrectives, $attachments, $uninvoiced, $customer, $settings, $throttled),
            'attachmentCount' => $attachments,
        ];
    }

    /**
     * The key of the first refusal `SendOrderInvoices` would raise, in its order.
     *
     * @param  Collection<int, Invoice>  $liveStandard
     * @param  Collection<int, Invoice>  $unsentCorrectives
     * @param  numeric-string  $uninvoiced
     */
    private function sendReasonKey(Order $order, Collection $liveStandard, Collection $unsentCorrectives, int $attachments, string $uninvoiced, ?Customer $customer, InvoiceSetting $settings, bool $throttled): ?string
    {
        if ($throttled) {
            return 'invoices.errors.send_throttled';
        }

        $recipientKey = $this->recipientRefusalKey($customer);

        if ($liveStandard->isEmpty()) {
            if ($order->isInvoiceOutOfDate()) {
                return 'invoices.errors.out_of_date';
            }

            if ($recipientKey !== null) {
                return $recipientKey;
            }

            if (bccomp($uninvoiced, '0.00', 2) <= 0) {
                if ($order->status === OrderStatus::Cancelled && $unsentCorrectives->isEmpty()) {
                    return 'invoices.errors.cancelled';
                }
            } else {
                if ($order->status === OrderStatus::Cancelled) {
                    return 'invoices.errors.cancelled';
                }

                if ($this->issuerIncomplete($settings)) {
                    return 'invoices.errors.issuer_incomplete';
                }
            }
        } elseif ($order->isInvoiceOutOfDate()) {
            return 'invoices.errors.out_of_date';
        }

        if ($attachments === 0) {
            return 'invoices.errors.nothing_to_send';
        }

        if ($attachments > (int) config('invoicing.delivery.max_attachments')) {
            return 'invoices.errors.too_many_attachments';
        }

        return $recipientKey;
    }

    /**
     * The per-invoice send, collect and undo state, and the latest delivery.
     *
     * @param  Collection<int, Invoice>  $orderInvoices
     * @param  Collection<int, InvoiceDelivery>  $invoiceDeliveries
     * @return array{canSend: bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}
     */
    private function invoiceFlags(Invoice $invoice, Order $order, Collection $orderInvoices, ?Customer $customer, bool $throttled, Collection $invoiceDeliveries): array
    {
        $outOfDate = $order->isInvoiceOutOfDate();

        $sendKey = match (true) {
            $throttled => 'invoices.errors.send_throttled',
            $outOfDate => 'invoices.errors.out_of_date',
            $invoice->type === InvoiceType::Standard && $invoice->voided_at !== null => 'invoices.errors.nothing_to_send',
            default => $this->recipientRefusalKey($customer),
        };

        $collectKey = match (true) {
            $outOfDate => 'invoices.errors.out_of_date',
            $invoice->voided_at !== null => 'invoices.errors.collect_voided',
            $invoice->type === InvoiceType::Corrective => 'invoices.errors.collect_corrective',
            $invoice->isCollected() => 'invoices.errors.already_collected',
            $order->status === OrderStatus::Cancelled => 'invoices.errors.collection_cancelled',
            default => null,
        };

        $undoKey = match (true) {
            $outOfDate => 'invoices.errors.out_of_date',
            ! $invoice->isCollected() => 'invoices.errors.not_collected',
            $invoice->voided_at !== null => 'invoices.errors.collect_voided',
            $orderInvoices->contains(fn (Invoice $other): bool => $other->corrects_invoice_id === $invoice->getKey()) => 'invoices.errors.undo_has_corrective',
            bccomp(app(ToNumericString::class)((string) $order->refunded_amount), '0.00', 2) > 0 => 'invoices.errors.undo_has_refund',
            $order->status === OrderStatus::Cancelled => 'invoices.errors.collection_cancelled',
            default => null,
        };

        $latest = $invoiceDeliveries->first();

        return [
            'canSend' => $sendKey === null,
            'sendReasonKey' => $sendKey,
            'canCollect' => $collectKey === null,
            'collectReasonKey' => $collectKey,
            'canUndo' => $undoKey === null,
            'undoReasonKey' => $undoKey,
            'lastDelivery' => $latest instanceof InvoiceDelivery ? [
                'status' => $latest->status,
                'isCopy' => $latest->is_copy,
                'recipientEmail' => $latest->recipient_email,
                'at' => ($latest->sent_at ?? $latest->failed_at ?? $latest->queued_at)->toImmutable(),
                'failureReason' => $latest->failure_reason === null ? null : mb_substr($latest->failure_reason, 0, ClassifyDeliveryFailure::MAX_LENGTH),
            ] : null,
        ];
    }

    /**
     * The mark-as-paid shortcut: the first state guard of `MarkOrderAsPaid`, then, when an invoice has to
     * be issued first, the refusals of issuing it.
     *
     * @param  Collection<int, Invoice>  $orderInvoices
     * @return array{available: bool, reasonKey: ?string}
     */
    private function markPaidState(Order $order, Collection $orderInvoices, ?Customer $customer, InvoiceSetting $settings): array
    {
        $key = match (true) {
            $order->status === OrderStatus::Cancelled => 'orders.payment.cancelled_blocked',
            $order->isInvoiceOutOfDate() => 'orders.payment.out_of_date',
            in_array($order->payment_status, [PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true) => 'orders.payment.refunded_blocked',
            ! $order->canMarkAsPaid() => 'orders.payment.already_paid',
            default => null,
        };

        if ($key === null) {
            $measured = clone $order;
            $measured->setAttribute('invoices_sum_total', $this->netInvoiced($orderInvoices));

            if ($measured->needsInvoiceToMarkAsPaid()) {
                $key = match (true) {
                    $this->issuerIncomplete($settings) => 'invoices.errors.issuer_incomplete',
                    $customer === null => 'invoices.errors.customer_missing',
                    default => null,
                };
            }
        }

        return ['available' => $key === null, 'reasonKey' => $key];
    }

    private function refundReasonKey(Order $order): ?string
    {
        return match (true) {
            ! $order->isRefundable() => 'orders.refunds.invalid_payment_state',
            $order->isInvoiceOutOfDate() => 'invoices.errors.out_of_date',
            default => null,
        };
    }

    /**
     * @param  Collection<int, Invoice>  $orderInvoices
     */
    private function cancelBlockedReasonKey(Collection $orderInvoices): ?string
    {
        $collected = $orderInvoices->contains(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->voided_at === null && $invoice->isCollected());

        return $collected ? 'orders.cancellation.collected_invoices' : null;
    }

    /**
     * What is left to invoice (never negative), as `ComputeOrderInvoiceBalance` computes it.
     *
     * @param  Collection<int, Invoice>  $orderInvoices
     * @return numeric-string
     */
    private function uninvoiced(Order $order, Collection $orderInvoices): string
    {
        $toNumeric = app(ToNumericString::class);
        $uninvoiced = bcsub($toNumeric($order->billableAmount()), $this->netInvoiced($orderInvoices), 2);

        return bccomp($uninvoiced, '0.00', 2) < 0 ? '0.00' : $uninvoiced;
    }

    /**
     * The signed sum of the totals of the order's invoices.
     *
     * @param  Collection<int, Invoice>  $orderInvoices
     * @return numeric-string
     */
    private function netInvoiced(Collection $orderInvoices): string
    {
        $toNumeric = app(ToNumericString::class);
        $net = '0.00';

        foreach ($orderInvoices as $invoice) {
            $net = bcadd($net, $toNumeric((string) $invoice->total), 2);
        }

        return $net;
    }

    /**
     * The key `ResolveInvoiceRecipient` would refuse with, or null when the customer's address is usable.
     */
    private function recipientRefusalKey(?Customer $customer): ?string
    {
        if ($customer === null) {
            return 'invoices.errors.customer_missing';
        }

        if ($customer->trashed()) {
            return 'invoices.errors.customer_deleted';
        }

        $usable = Validator::make(['email' => (string) $customer->email], ['email' => $this->invoiceRecipientEmailRules()])->passes();

        return $usable ? null : 'invoices.errors.customer_email_unusable';
    }

    private function issuerIncomplete(InvoiceSetting $settings): bool
    {
        return blank($settings->issuer_legal_name) || blank($settings->issuer_tax_id) || blank($settings->issuer_address_line1);
    }

    private function invoiceState(Invoice $invoice): string
    {
        return match (true) {
            $invoice->type === InvoiceType::Corrective => 'corrective',
            $invoice->voided_at !== null => 'voided',
            default => 'live',
        };
    }
}
