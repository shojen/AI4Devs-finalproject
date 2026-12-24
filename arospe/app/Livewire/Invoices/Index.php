<?php

namespace App\Livewire\Invoices;

use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Actions\Invoices\ListInvoices;
use App\Actions\Invoices\SendInvoice;
use App\Concerns\ChecksAbilitiesSafely;
use App\Concerns\InvoiceValidationRules;
use App\Enums\InvoiceDeliveryStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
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
