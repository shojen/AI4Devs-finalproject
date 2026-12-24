<?php

namespace App\Livewire\Invoices;

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Actions\Invoices\ListCollectionPaymentMethods;
use App\Actions\Invoices\ListInvoices;
use App\Actions\Invoices\SendInvoice;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Concerns\ChecksAbilitiesSafely;
use App\Concerns\InvoiceValidationRules;
use App\Enums\InvoiceDeliveryStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The Billing section (story 0110): every invoice and corrective invoice, newest first, with filters
 * that live in the URL, pagination, a download link and a send action per row.
 *
 * The only writes are `confirmSendInvoice()` / `sendInvoice()` / `cancelSend()` (the send dialog) and
 * `clearFilters()` (state only); the public-method allow-list is pinned by a reflection test and later
 * stories (0110a, 0114) extend it deliberately. Row availability comes from `DescribeOrderInvoicing`
 * (never re-derived here); `sendInvoice()` calls the action unconditionally so a forged call is refused
 * and logged by the action. The recipient e-mail is read per render, only while the dialog is open and
 * only for an `invoices.send` holder; it is never taken from the row states and never stored.
 *
 * Filters are plain strings with defaults omitted from the URL. A bad link never throws: `mount()` and
 * every `updated*()` hook (Livewire swallows exceptions in `updating*`) reset any invalid filter.
 *
 * @property-read LengthAwarePaginator<int, array{id: string, number: string, type: InvoiceType, issuedAt: CarbonImmutable, orderId: string, orderNumber: string, recipientName: string, total: string, remaining: string, state: string, collected: bool}> $invoices
 * @property-read array<string, array{canSend: bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}> $rowStates
 * @property-read bool $canSendInvoices
 * @property-read bool $canViewOrders
 * @property-read bool $canCollectInvoices
 * @property-read bool $canUndoCollections
 * @property-read list<array{id: string, name: string, code: string, defaultType: ?OrderPaymentType}> $collectPaymentMethods
 * @property-read string $dialogInvoiceNumber
 * @property-read array{id: string, number: string, recipientEmail: string, resends: bool}|null $sendDialog
 */
#[Title('Billing')]
class Index extends Component
{
    use ChecksAbilitiesSafely;
    use InvoiceValidationRules;
    use WithPagination;

    private const int PAGE_SIZE = 25;

    #[Url(as: 'type', except: '')]
    public string $type = '';

    #[Url(as: 'state', except: '')]
    public string $state = '';

    #[Url(as: 'collected', except: '')]
    public string $collected = '';

    #[Url(as: 'from', except: '')]
    public string $issuedFrom = '';

    #[Url(as: 'to', except: '')]
    public string $issuedTo = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /**
     * The invoice the open send dialog refers to. `#[Locked]`: the client can never write it, only ask
     * `confirmSendInvoice()` to store one that matches a listed, sendable row.
     */
    #[Locked]
    public ?string $pendingInvoiceId = null;

    /**
     * Bound by the send dialog; opened only by `confirmSendInvoice()`.
     */
    public bool $showSendConfirm = false;

    /**
     * The invoice the open collect dialog refers to (story 0110a). `#[Locked]`: only `openCollectModal()`
     * stores one, and only for a listed row the describer allows to collect.
     */
    #[Locked]
    public ?string $collectInvoiceId = null;

    /**
     * The invoice the open undo dialog refers to; same contract as `$collectInvoiceId`.
     */
    #[Locked]
    public ?string $undoInvoiceId = null;

    public bool $showCollectModal = false;

    public bool $showUndoDialog = false;

    /**
     * The refusal of the collect action, shown inside the collect dialog, which stays open.
     */
    public ?string $collectError = null;

    /**
     * The collect dialog's selections. Client-writable, so `collectInvoice()` validates both.
     */
    public string $collectPaymentMethodId = '';

    public string $collectType = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Invoice::class);

        $this->sanitizeFilters();
    }

    public function updatedType(): void
    {
        $this->filterChanged();
    }

    public function updatedState(): void
    {
        $this->filterChanged();
    }

    public function updatedCollected(): void
    {
        $this->filterChanged();
    }

    public function updatedIssuedFrom(): void
    {
        $this->filterChanged();
    }

    public function updatedIssuedTo(): void
    {
        $this->filterChanged();
    }

    public function updatedSearch(): void
    {
        $this->filterChanged();
    }

    /**
     * Restore every filter default and return to page 1.
     */
    public function clearFilters(): void
    {
        $this->type = '';
        $this->state = '';
        $this->collected = '';
        $this->issuedFrom = '';
        $this->issuedTo = '';
        $this->search = '';

        $this->resetErrorBag();
        $this->resetPage();
        $this->forgetRows();
    }

    /**
     * The current page of invoices.
     *
     * @return LengthAwarePaginator<int, array{id: string, number: string, type: InvoiceType, issuedAt: CarbonImmutable, orderId: string, orderNumber: string, recipientName: string, total: string, remaining: string, state: string, collected: bool}>
     */
    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        return app(ListInvoices::class)($this->activeFilters(), self::PAGE_SIZE);
    }

    /**
     * What each listed invoice allows, and its last delivery, keyed by invoice id (four statements
     * whatever the page size).
     *
     * @return array<string, array{canSend: bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}>
     */
    #[Computed]
    public function rowStates(): array
    {
        return app(DescribeOrderInvoicing::class)->forInvoices($this->pageIds());
    }

    #[Computed]
    public function canSendInvoices(): bool
    {
        return $this->allowsSafely('send', Invoice::class);
    }

    /**
     * Whether the order cell may link to the order: the target route gates on `orders.view`.
     */
    #[Computed]
    public function canViewOrders(): bool
    {
        return $this->allowsSafely('viewAny', Order::class);
    }

    #[Computed]
    public function canCollectInvoices(): bool
    {
        return $this->allowsSafely('collect', Invoice::class);
    }

    #[Computed]
    public function canUndoCollections(): bool
    {
        return $this->allowsSafely('uncollect', Invoice::class);
    }

    /**
     * The methods the collect dialog offers; read only while that dialog is open.
     *
     * @return list<array{id: string, name: string, code: string, defaultType: ?OrderPaymentType}>
     */
    #[Computed]
    public function collectPaymentMethods(): array
    {
        return app(ListCollectionPaymentMethods::class)();
    }

    /**
     * The number of the invoice a collect or undo dialog refers to; empty when none is open.
     */
    #[Computed]
    public function dialogInvoiceNumber(): string
    {
        $id = $this->collectInvoiceId ?? $this->undoInvoiceId;

        if ($id === null) {
            return '';
        }

        return (string) Invoice::query()->whereKey($id)->value('number');
    }

    /**
     * What the open send dialog shows: the invoice number, whether the send is a copy and the
     * recipient, read through the describer for an `invoices.send` holder only. Null while no dialog is
     * pending.
     *
     * @return array{id: string, number: string, recipientEmail: string, resends: bool}|null
     */
    #[Computed]
    public function sendDialog(): ?array
    {
        if ($this->pendingInvoiceId === null || ! $this->canSendInvoices) {
            return null;
        }

        $invoice = Invoice::query()->with('order')->find($this->pendingInvoiceId);

        if ($invoice === null) {
            return null;
        }

        $lastDelivery = $this->rowStates[$invoice->id]['lastDelivery'] ?? null;
        $recipientEmail = app(DescribeOrderInvoicing::class)($invoice->order)['send']['recipientEmail'];

        return [
            'id' => (string) $invoice->id,
            'number' => (string) $invoice->number,
            'recipientEmail' => (string) $recipientEmail,
            'resends' => $lastDelivery !== null && $lastDelivery['status'] !== InvoiceDeliveryStatus::Failed,
        ];
    }

    /**
     * Open the send dialog for a listed invoice that may be sent. A silent no-op otherwise: a forged
     * opener opens nothing, and a following forged `sendInvoice()` reaches the action, which refuses
     * and logs it.
     */
    public function confirmSendInvoice(string $invoiceId): void
    {
        if (! $this->canSendInvoices
            || ! in_array($invoiceId, $this->pageIds(), true)
            || ! ($this->rowStates[$invoiceId]['canSend'] ?? false)) {
            return;
        }

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->pendingInvoiceId = (string) $invoice->getKey();
        unset($this->sendDialog);

        $this->showSendConfirm = true;
    }

    public function cancelSend(): void
    {
        $this->closeSendDialog();
    }

    /**
     * Send the pending invoice. Re-loads it from the locked id and calls the action unconditionally (it
     * authorizes, logs a refusal and decides original or copy); an AuthorizationException is never caught.
     */
    public function sendInvoice(SendInvoice $sendInvoice): void
    {
        if ($this->pendingInvoiceId === null) {
            return;
        }

        $invoice = Invoice::query()->find($this->pendingInvoiceId);

        $this->closeSendDialog();

        if ($invoice === null) {
            return;
        }

        try {
            $delivery = $sendInvoice($invoice);
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: (string) $exception->validator->errors()->first());

            return;
        }

        Flux::toast(variant: 'success', text: __($delivery->is_copy ? 'invoices.index.send.sent_copy' : 'invoices.index.send.sent_original', [
            'number' => $invoice->number,
        ]));
    }

    /**
     * Open the collect dialog for a listed invoice the describer allows to collect, preselecting the
     * first method and its default type. A silent no-op otherwise.
     */
    public function openCollectModal(string $invoiceId): void
    {
        $this->resetErrorBag();

        if (! $this->canCollectInvoices
            || ! in_array($invoiceId, $this->pageIds(), true)
            || ! ($this->rowStates[$invoiceId]['canCollect'] ?? false)) {
            return;
        }

        $first = $this->collectPaymentMethods[0] ?? null;

        $this->showUndoDialog = false;
        $this->undoInvoiceId = null;
        $this->collectInvoiceId = $invoiceId;
        $this->collectError = null;
        $this->collectPaymentMethodId = $first['id'] ?? '';
        $this->collectType = $first === null || $first['defaultType'] === null ? '' : $first['defaultType']->value;
        $this->showCollectModal = true;
        unset($this->dialogInvoiceNumber);
    }

    /**
     * Choosing another method selects its default payment type, when it has one.
     */
    public function updatedCollectPaymentMethodId(): void
    {
        $this->resetErrorBag('collectPaymentMethodId');

        if (! $this->showCollectModal || ! $this->canCollectInvoices) {
            return;
        }

        $method = collect($this->collectPaymentMethods)->firstWhere('id', $this->collectPaymentMethodId);

        if ($method !== null && $method['defaultType'] !== null) {
            $this->collectType = $method['defaultType']->value;
        }
    }

    /**
     * Mark the pending invoice as collected. Method and type are client input: validated against the
     * listed methods and the enum, then resolved server-side; an action refusal stays in the dialog. The
     * action runs without a permission pre-check, so a holder who lost the permission after opening the
     * dialog is refused and logged; without a locked id it is a silent no-op.
     */
    public function collectInvoice(CollectInvoice $collectInvoice): void
    {
        $this->resetErrorBag();

        if ($this->collectInvoiceId === null) {
            return;
        }

        $invoice = Invoice::query()->find($this->collectInvoiceId);

        if ($invoice === null) {
            $this->closeCollectModal();

            return;
        }

        $this->collectError = null;

        $this->validate([
            'collectPaymentMethodId' => ['required', 'string', Rule::in(array_column($this->collectPaymentMethods, 'id'))],
            'collectType' => ['required', 'string', Rule::enum(OrderPaymentType::class)],
        ]);

        $method = PaymentMethod::query()->find($this->collectPaymentMethodId);

        if ($method === null) {
            $this->collectError = __('invoices.errors.payment_method_missing');
            $this->forgetRows();

            return;
        }

        try {
            $collected = $collectInvoice($invoice, $method, OrderPaymentType::from($this->collectType));
        } catch (ValidationException $exception) {
            $this->collectError = (string) $exception->validator->errors()->first();
            $this->forgetRows();

            return;
        }

        $order = $collected->order;

        $this->closeCollectModal();

        Flux::toast(variant: 'success', text: __('invoices.collect.done', [
            'debt' => $order->debt(),
            'status' => __('orders.payment_statuses.'.$order->payment_status->value),
        ]));
    }

    public function closeCollectModal(): void
    {
        $this->showCollectModal = false;
        $this->collectInvoiceId = null;
        $this->collectError = null;
        $this->collectPaymentMethodId = '';
        $this->collectType = '';

        $this->forgetRows();
        unset($this->collectPaymentMethods, $this->dialogInvoiceNumber);
    }

    /**
     * Open the undo dialog for a listed collected invoice the describer allows to undo. A silent no-op
     * otherwise.
     */
    public function confirmUndoCollection(string $invoiceId): void
    {
        $this->resetErrorBag();

        if (! $this->canUndoCollections
            || ! in_array($invoiceId, $this->pageIds(), true)
            || ! ($this->rowStates[$invoiceId]['canUndo'] ?? false)) {
            return;
        }

        $this->showCollectModal = false;
        $this->collectInvoiceId = null;
        $this->collectError = null;
        $this->undoInvoiceId = $invoiceId;
        $this->showUndoDialog = true;
        unset($this->dialogInvoiceNumber);
    }

    /**
     * Undo the pending invoice's collection. A refusal toasts the action's message and closes the dialog.
     */
    public function undoCollection(UndoInvoiceCollection $undoInvoiceCollection): void
    {
        if ($this->undoInvoiceId === null) {
            return;
        }

        $invoice = Invoice::query()->find($this->undoInvoiceId);

        $this->cancelUndo();

        if ($invoice === null) {
            return;
        }

        try {
            $undoInvoiceCollection($invoice);
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: (string) $exception->validator->errors()->first());

            return;
        }

        Flux::toast(variant: 'success', text: __('invoices.undo.done'));
    }

    public function cancelUndo(): void
    {
        $this->showUndoDialog = false;
        $this->undoInvoiceId = null;

        $this->forgetRows();
        unset($this->dialogInvoiceNumber);
    }

    /**
     * The ids of the listed page, in order.
     *
     * @return list<string>
     */
    private function pageIds(): array
    {
        return array_values(array_map(fn (array $row): string => $row['id'], $this->invoices->items()));
    }

    /**
     * The filters handed to the query, under the keys `ListInvoices` reads. A range whose "to" is
     * before its "from" leaves the list unchanged by ignoring the "to".
     *
     * @return array<string, string>
     */
    private function activeFilters(): array
    {
        $to = $this->issuedTo;

        if ($this->issuedFrom !== '' && $to !== '' && $to < $this->issuedFrom) {
            $to = '';
        }

        return [
            'type' => $this->type,
            'state' => $this->state,
            'collected' => $this->collected,
            'issued_from' => $this->issuedFrom,
            'issued_to' => $to,
            'search' => $this->search,
        ];
    }

    private function filterChanged(): void
    {
        $this->resetErrorBag();
        $this->sanitizeFilters();
        $this->forgetRows();
        $this->resetPage();

        if ($this->issuedFrom !== '' && $this->issuedTo !== '' && $this->issuedTo < $this->issuedFrom) {
            $this->addError('issuedTo', __('invoices.index.filters.range_error'));
        }
    }

    /**
     * Reset every filter that fails its rule to the default, so a stale or pasted link never throws.
     */
    private function sanitizeFilters(): void
    {
        $values = [
            'type' => $this->type,
            'state' => $this->state,
            'collected' => $this->collected,
            'issued_from' => $this->issuedFrom,
            'issued_to' => $this->issuedTo,
            'search' => $this->search,
        ];

        $failed = Validator::make($values, $this->invoiceFilterRules())->errors()->keys();

        foreach ($failed as $key) {
            match ($key) {
                'type' => $this->type = '',
                'state' => $this->state = '',
                'collected' => $this->collected = '',
                'issued_from' => $this->issuedFrom = '',
                'issued_to' => $this->issuedTo = '',
                'search' => $this->search = '',
                default => null,
            };
        }
    }

    private function closeSendDialog(): void
    {
        $this->showSendConfirm = false;
        $this->pendingInvoiceId = null;

        $this->forgetRows();
        unset($this->sendDialog);
    }

    private function forgetRows(): void
    {
        unset($this->invoices, $this->rowStates);
    }
}
