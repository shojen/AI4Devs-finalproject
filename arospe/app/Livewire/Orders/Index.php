<?php

namespace App\Livewire\Orders;

use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Actions\Invoices\SendOrderInvoices;
use App\Actions\Orders\MarkOrderAsPaid;
use App\Concerns\ResolvesFlagReasonLabel;
use App\Enums\OrderPaymentType;
use App\Enums\PaymentMethodCode;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The order book: a newest-first list (story 0055, PRD §3.2) with two writes, "Mark as paid"
 * (story 0085) and "Send invoice" (story 0109a).
 *
 * `markAsPaid()` and `sendInvoices()` are the ONLY public methods that mutate anything -- every other
 * write lives on the detail screen (App\Livewire\Orders\Show). `confirmMarkAsPaid()` /
 * `dismissMarkAsPaid()` / `confirmSendInvoices()` / `dismissSendInvoices()` only toggle dialog state
 * and `confirmingPaidRow` / `confirmingSendRow` are read-only computeds. The public-method allow-list
 * is asserted by a reflection test rather than left to inspection (a new public method forces a
 * deliberate decision); reflection cannot prove WHICH method writes, so this docblock states it.
 *
 * Both actions are called unconditionally (never behind a bare `Gate::authorize`) so a forged call by
 * an actor without the permission is refused AND logged by the action itself; the buttons are only
 * hidden for such an actor, and the payment method is resolved server-side, never from the client.
 * The row's `invoiceSend` state is a hint from `DescribeOrderInvoicing::forOrders()` (four statements
 * whatever the number of orders); enforcement stays in the action. The customer's e-mail is read per
 * render for the one confirming order only, never kept as state and never logged.
 *
 * `orders()` implements story 0045's D-6 list contract: `created_at desc, id desc` with
 * `with('customer')` ONLY -- deliberately not D-14's five-relation detail contract, since nothing
 * on a list row comes from `items`, `paymentMethod`, `salesRegion` or `shippingRate`. The `id`
 * tie-break is not decoration: UUID v7 is time-ordered, so orders sharing a `created_at` second
 * still sort deterministically. The customer is loaded `withTrashed()` because orders may
 * legitimately reference a soft-deleted customer (0045 D-12) and `Order::customer()` carries no
 * such scope -- without it `customerName` would fatal on a null.
 *
 * @property-read bool $canViewCustomers
 * @property-read bool $canSendInvoices
 * @property-read bool $canCreateInvoices
 * @property-read array<int, array{id: string, orderNumber: string, customerId: string, customerName: string, customerLinkable: bool, status: string, statusLabel: string, paymentStatus: string, paymentStatusLabel: string, total: string, createdAt: string, isFlagged: bool, flagReasonLabel: string|null, debt: string, needsInvoice: bool, canMarkPaid: bool, invoiceSend: array{mode: string, reasonKey: ?string}}> $orders
 * @property-read array{id: string, orderNumber: string, customerId: string, customerName: string, customerLinkable: bool, status: string, statusLabel: string, paymentStatus: string, paymentStatusLabel: string, total: string, createdAt: string, isFlagged: bool, flagReasonLabel: string|null, debt: string, needsInvoice: bool, canMarkPaid: bool, invoiceSend: array{mode: string, reasonKey: ?string}}|null $confirmingPaidRow
 */
#[Title('Orders')]
class Index extends Component
{
    use ResolvesFlagReasonLabel;

    /**
     * Bound by the confirmation modal; opened only by `confirmMarkAsPaid()`.
     */
    public bool $showMarkPaidConfirm = false;

    /**
     * The order the open dialog refers to. `#[Locked]`: the client can never write the id, only ask
     * `confirmMarkAsPaid()` to store one that matches a server-built row.
     */
    #[Locked]
    public ?string $confirmingPaidOrderId = null;

    /**
     * Bound by the send-invoice dialog; opened only by `confirmSendInvoices()`.
     */
    public bool $showSendConfirm = false;

    /**
     * The order the open send dialog refers to. `#[Locked]` like `confirmingPaidOrderId`.
     */
    #[Locked]
    public ?string $confirmingSendOrderId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Order::class);
    }

    /**
     * Whether the customer cell may link to the customer's detail screen: the target route gates
     * on `customers.view`, so an actor holding only `orders.view` would otherwise be handed a link
     * to a 403.
     */
    #[Computed]
    public function canViewCustomers(): bool
    {
        return Gate::allows('viewAny', Customer::class);
    }

    /**
     * Whether the actor may send invoices: gates the send button and the recipient lookup.
     */
    #[Computed]
    public function canSendInvoices(): bool
    {
        return Gate::allows('send', Invoice::class);
    }

    /**
     * Whether the actor may issue invoices: "Issue and send" needs it on top of `invoices.send`.
     */
    #[Computed]
    public function canCreateInvoices(): bool
    {
        return Gate::allows('create', Invoice::class);
    }

    /**
     * The order rows, newest first.
     *
     * `total` stays the raw `decimal:2` STRING the model casts it to -- no float cast anywhere on
     * this path (D-7). `paymentStatusLabel` is resolved from the lang file directly because
     * `PaymentStatus` carries no `label()` and `app/Enums/**` is out of this story's scope.
     *
     * @return array<int, array{id: string, orderNumber: string, customerId: string, customerName: string, customerLinkable: bool, status: string, statusLabel: string, paymentStatus: string, paymentStatusLabel: string, total: string, createdAt: string, isFlagged: bool, flagReasonLabel: string|null, debt: string, needsInvoice: bool, canMarkPaid: bool, invoiceSend: array{mode: string, reasonKey: ?string}}>
     */
    #[Computed]
    public function orders(): array
    {
        $canLinkCustomers = $this->canViewCustomers;
        $canCreateInvoices = $this->canCreateInvoices;

        $orders = Order::query()
            ->with(['customer' => fn ($query) => $query->withTrashed()])
            ->withSum('invoices', 'total')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        $invoicing = app(DescribeOrderInvoicing::class)->forOrders($orders);

        return $orders
            ->map(function (Order $order) use ($canLinkCustomers, $canCreateInvoices, $invoicing): array {
                $needsInvoice = $order->needsInvoiceToMarkAsPaid();

                return [
                    'id' => $order->id,
                    'orderNumber' => $order->order_number,
                    'customerId' => $order->customer_id,
                    'customerName' => $order->customer->name,
                    'customerLinkable' => $canLinkCustomers && ! $order->customer->trashed(),
                    'status' => $order->status->value,
                    'statusLabel' => $order->status->label(),
                    'paymentStatus' => $order->payment_status->value,
                    'paymentStatusLabel' => __('orders.payment_statuses.'.$order->payment_status->value),
                    'total' => $order->total,
                    'createdAt' => $order->created_at?->format('d/m/Y H:i') ?? '',
                    'isFlagged' => $order->flagged_for_review,
                    'flagReasonLabel' => $order->flagged_for_review ? $this->flagReasonLabel($order->flag_reason) : null,
                    'debt' => $order->debt(),
                    'needsInvoice' => $needsInvoice,
                    'canMarkPaid' => $order->canMarkAsPaid()
                        && Gate::allows('markPaid', $order)
                        && (! $needsInvoice || $canCreateInvoices),
                    'invoiceSend' => [
                        'mode' => $invoicing[$order->id]['send']['mode'],
                        'reasonKey' => $invoicing[$order->id]['send']['reasonKey'],
                    ],
                ];
            })
            ->all();
    }

    /**
     * The summary line, resolved with `trans_choice()` -- one plural-aware key, never a PHP ternary.
     */
    #[Computed]
    public function ordersSummary(): string
    {
        $count = count($this->orders);

        return trans_choice('orders.index.summary', $count, ['count' => $count]);
    }

    /**
     * The row the open dialog refers to: the server-built row whose id is `confirmingPaidOrderId`
     * AND which may be marked as paid. Null for no id, an unknown id or an ineligible row.
     *
     * @return array{id: string, orderNumber: string, customerId: string, customerName: string, customerLinkable: bool, status: string, statusLabel: string, paymentStatus: string, paymentStatusLabel: string, total: string, createdAt: string, isFlagged: bool, flagReasonLabel: string|null, debt: string, needsInvoice: bool, canMarkPaid: bool, invoiceSend: array{mode: string, reasonKey: ?string}}|null
     */
    #[Computed]
    public function confirmingPaidRow(): ?array
    {
        if ($this->confirmingPaidOrderId === null) {
            return null;
        }

        $row = collect($this->orders)->firstWhere('id', $this->confirmingPaidOrderId);

        return $row !== null && $row['canMarkPaid'] ? $row : null;
    }

    /**
     * Store the id (only when it matches a listed row) and open the dialog only when that row may be
     * marked. No authorization here on purpose: a forged opener by an unauthorized actor opens no
     * dialog, but a following forged `markAsPaid()` reaches the action, which refuses and logs it.
     */
    public function confirmMarkAsPaid(string $orderId): void
    {
        if (! collect($this->orders)->contains('id', $orderId)) {
            return;
        }

        $this->confirmingPaidOrderId = $orderId;
        unset($this->confirmingPaidRow);

        $this->showMarkPaidConfirm = $this->confirmingPaidRow !== null;
    }

    public function dismissMarkAsPaid(): void
    {
        $this->closeMarkPaidConfirm();
    }

    /**
     * The list's only write. Re-loads the order (never trusts the row snapshot) and calls the action
     * unconditionally: it authorizes (and logs a refusal), checks the state and writes. An
     * AuthorizationException is deliberately not caught -- the action already logged it and it
     * surfaces as a 403.
     */
    public function markAsPaid(MarkOrderAsPaid $markOrderAsPaid): void
    {
        $order = $this->confirmingPaidOrderId === null ? null : Order::query()->find($this->confirmingPaidOrderId);

        if ($order === null) {
            $this->closeMarkPaidConfirm();
            Flux::toast(variant: 'danger', text: __('orders.payment.not_found'));

            return;
        }

        $paymentMethod = PaymentMethod::query()->where('code', PaymentMethodCode::BankTransfer)->firstOrFail();

        try {
            $marked = $markOrderAsPaid($order, $paymentMethod, OrderPaymentType::Transfer);
        } catch (ValidationException $exception) {
            $this->closeMarkPaidConfirm();
            Flux::toast(variant: 'danger', text: (string) $exception->validator->errors()->first());

            return;
        }

        $this->closeMarkPaidConfirm();
        Flux::toast(variant: 'success', text: $marked->payment_status === PaymentStatus::Paid
            ? __('orders.payment.marked', ['number' => $order->order_number])
            : __('orders.payment.settled', ['number' => $order->order_number, 'status' => __('orders.payment_statuses.'.$marked->payment_status->value)]));
    }

    /**
     * The row the open send dialog refers to, plus what the dialog shows beyond the row: the
     * recipient e-mail, the number of invoices in the e-mail and the amount an "Issue and send"
     * issues. Null for no id, an unknown id or a row that cannot be sent. The e-mail is read per
     * render through the describer, only for an actor who may send, and is never stored.
     *
     * @return array{id: string, orderNumber: string, invoiceSend: array{mode: string, reasonKey: ?string}, recipientEmail: ?string, attachmentCount: int, issueAmount: string}|null
     */
    #[Computed]
    public function confirmingSendRow(): ?array
    {
        if ($this->confirmingSendOrderId === null) {
            return null;
        }

        $row = collect($this->orders)->firstWhere('id', $this->confirmingSendOrderId);

        if ($row === null || $row['invoiceSend']['mode'] === 'none' || $row['invoiceSend']['reasonKey'] !== null) {
            return null;
        }

        $recipientEmail = null;
        $attachmentCount = 1;
        $issueAmount = '0.00';

        if ($this->canSendInvoices) {
            $order = Order::query()->find($row['id']);

            if ($order !== null) {
                $description = app(DescribeOrderInvoicing::class)($order);
                $recipientEmail = $description['send']['recipientEmail'];
                $issueAmount = $description['figures']['uninvoiced'];
                $attachmentCount = collect($description['invoices'])
                    ->filter(fn (array $invoice): bool => match ($invoice['state']) {
                        'live' => true,
                        'corrective' => ! in_array($invoice['lastDelivery']['status']->value ?? null, ['queued', 'sent'], true),
                        default => false,
                    })
                    ->count();
                $attachmentCount = max(1, $attachmentCount);
            }
        }

        return [
            'id' => $row['id'],
            'orderNumber' => $row['orderNumber'],
            'invoiceSend' => $row['invoiceSend'],
            'recipientEmail' => $recipientEmail,
            'attachmentCount' => $attachmentCount,
            'issueAmount' => $issueAmount,
        ];
    }

    /**
     * Store the id (only when it matches a listed row that can be sent) and open the dialog. No
     * authorization on purpose: a forged opener opens nothing useful, and a following forged
     * `sendInvoices()` reaches the action, which refuses and logs it.
     */
    public function confirmSendInvoices(string $orderId): void
    {
        $row = collect($this->orders)->firstWhere('id', $orderId);

        if ($row === null
            || $row['invoiceSend']['mode'] === 'none'
            || $row['invoiceSend']['reasonKey'] !== null
            || ($row['invoiceSend']['mode'] === 'issue_and_send' && ! $this->canCreateInvoices)) {
            return;
        }

        $this->confirmingSendOrderId = $orderId;
        unset($this->confirmingSendRow);

        $this->showSendConfirm = true;
    }

    public function dismissSendInvoices(): void
    {
        $this->closeSendConfirm();
    }

    /**
     * The list's second write. Re-loads the order by the locked id (a cleared id makes a second call a
     * silent no-op) and calls the action unconditionally: it authorizes (and logs a refusal), checks
     * the state, issues when needed and queues. An AuthorizationException is deliberately not caught.
     */
    public function sendInvoices(SendOrderInvoices $sendOrderInvoices): void
    {
        if ($this->confirmingSendOrderId === null) {
            return;
        }

        $order = Order::query()->find($this->confirmingSendOrderId);

        if ($order === null) {
            $this->closeSendConfirm();
            Flux::toast(variant: 'danger', text: __('orders.payment.not_found'));

            return;
        }

        $this->closeSendConfirm();

        try {
            $deliveries = $sendOrderInvoices($order);
        } catch (ValidationException $exception) {
            $errors = $exception->validator->errors();

            if ($errors->has('delivery')) {
                Flux::toast(variant: 'warning', text: __('orders.invoice_send.issued_not_queued'));

                return;
            }

            Flux::toast(variant: 'danger', text: (string) $errors->first());

            return;
        }

        $numbers = Invoice::query()
            ->whereIn('id', collect($deliveries)->pluck('invoice_id')->all())
            ->orderBy('number')
            ->pluck('number')
            ->implode(', ');

        Flux::toast(variant: 'success', text: __('orders.invoice_send.queued', [
            'numbers' => $numbers,
            'email' => $deliveries[0]->recipient_email ?? '',
        ]));
    }

    /**
     * Clear the send dialog state and drop the memoised rows so the list re-reads in place.
     */
    private function closeSendConfirm(): void
    {
        $this->showSendConfirm = false;
        $this->confirmingSendOrderId = null;

        unset($this->orders, $this->confirmingSendRow);
    }

    /**
     * Clear the dialog state and drop the memoised rows so the list re-reads in place.
     */
    private function closeMarkPaidConfirm(): void
    {
        $this->showMarkPaidConfirm = false;
        $this->confirmingPaidOrderId = null;

        unset($this->orders, $this->ordersSummary, $this->confirmingPaidRow);
    }
}
