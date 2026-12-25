<?php
/**
 * View for App\Livewire\Invoices\Index (story 0110). Flat path, not invoices/index.blade.php -- Livewire's
 * Finder strips a trailing ".index" segment for an Index component in a subfolder, the same exception
 * Orders\Index relies on; see
 * docs/conventions/naming/livewire-components-and-views.md#exception-a-component-named-index-resolves-to-its-parent-folders-name.
 *
 * One markup serves both widths: a `flux:table` from `md`, and below it every row turns into a stacked
 * card through `max-md:` utilities, so each `data-test` hook exists exactly once. No "Create invoice"
 * button in this story (0114 adds it to the header and to the empty state); the empty slot
 * `invoice-row-actions-slot-{id}` is where 0110a puts collect and undo.
 */
?>
<div class="w-full">
    <x-slot:heading>{{ __('invoices.index.title') }}</x-slot:heading>
    <x-slot:subheading>{{ __('invoices.index.subtitle') }}</x-slot:subheading>

    <div>
        <flux:subheading>
            {{ trans_choice('invoices.index.summary', $this->invoices->total(), ['count' => $this->invoices->total()]) }}
        </flux:subheading>
    </div>

    <div class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6">
        <flux:input
            wire:model.live.debounce.400ms="search"
            type="search"
            icon="magnifying-glass"
            :placeholder="__('invoices.index.filters.search_placeholder')"
            :aria-label="__('invoices.index.filters.search_placeholder')"
            maxlength="100"
            data-test="filter-search"
        />

        <flux:select wire:model.live="type" :label="__('invoices.index.filters.type')" data-test="filter-type">
            <flux:select.option value="">{{ __('invoices.index.filters.all') }}</flux:select.option>
            <flux:select.option value="standard">{{ __('invoices.badges.standard') }}</flux:select.option>
            <flux:select.option value="corrective">{{ __('invoices.badges.corrective') }}</flux:select.option>
        </flux:select>

        <flux:select wire:model.live="state" :label="__('invoices.index.filters.state')" data-test="filter-state">
            <flux:select.option value="">{{ __('invoices.index.filters.all') }}</flux:select.option>
            <flux:select.option value="live">{{ __('invoices.index.filters.live') }}</flux:select.option>
            <flux:select.option value="voided">{{ __('invoices.badges.voided') }}</flux:select.option>
        </flux:select>

        <flux:select wire:model.live="collected" :label="__('invoices.index.filters.collected')" data-test="filter-collected">
            <flux:select.option value="">{{ __('invoices.index.filters.all') }}</flux:select.option>
            <flux:select.option value="yes">{{ __('invoices.badges.collected') }}</flux:select.option>
            <flux:select.option value="no">{{ __('invoices.badges.not_collected') }}</flux:select.option>
        </flux:select>

        <flux:input wire:model.live="issuedFrom" type="date" :label="__('invoices.index.filters.from')" data-test="filter-from" />

        <flux:input wire:model.live="issuedTo" type="date" :label="__('invoices.index.filters.to')" data-test="filter-to" />
    </div>

    <div class="mt-3">
        <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="clearFilters" class="cursor-pointer!" data-test="clear-filters">
            {{ __('invoices.index.filters.clear') }}
        </flux:button>
    </div>

    <div class="mt-6">
        @if ($this->invoices->total() > 0)
            <flux:table class="max-md:block max-md:whitespace-normal">
                <flux:table.columns class="max-md:hidden">
                    <flux:table.column>{{ __('invoices.index.columns.number') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.type') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.panel.columns.issued') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.order') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.customer') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.panel.columns.total') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.panel.columns.remaining') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.state') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.collected') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.delivery') }}</flux:table.column>
                    <flux:table.column>{{ __('invoices.index.columns.actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows class="max-md:block">
                    @foreach ($this->invoices as $invoice)
                        @php
                            $isCorrective = $invoice['state'] === 'corrective';
                            $rowState = $this->rowStates[$invoice['id']] ?? null;
                            $delivery = $rowState['lastDelivery'] ?? null;
                            $cellClass = 'max-md:flex max-md:items-center max-md:justify-between max-md:gap-3 max-md:border-0! max-md:px-0 max-md:py-1';
                            $labelClass = 'text-xs font-medium text-zinc-500 md:hidden dark:text-zinc-400';
                        @endphp

                        <flux:table.row
                            :key="$invoice['id']"
                            data-test="invoice-row-{{ $invoice['id'] }}"
                            class="max-md:mb-3 max-md:block max-md:rounded-lg max-md:border max-md:border-zinc-200 max-md:p-3 dark:max-md:border-zinc-700"
                        >
                            <flux:table.cell :class="$cellClass" variant="strong">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.number') }}</span>
                                <span class="font-mono" data-test="invoice-number-{{ $invoice['id'] }}">{{ $invoice['number'] }}</span>
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.type') }}</span>
                                <x-invoice.type-badge :type="$invoice['type']" />
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.panel.columns.issued') }}</span>
                                <span>{{ $invoice['issuedAt']->format('d/m/Y') }}</span>
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.order') }}</span>
                                @if ($this->canViewOrders)
                                    <a href="{{ route('orders.show', $invoice['orderId']) }}" wire:navigate class="hover:underline">{{ $invoice['orderNumber'] }}</a>
                                @else
                                    <span>{{ $invoice['orderNumber'] }}</span>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.customer') }}</span>
                                <span class="max-md:text-end">{{ $invoice['recipientName'] }}</span>
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.panel.columns.total') }}</span>
                                <x-money :amount="$invoice['total']" @class(['text-red-600 dark:text-red-400' => $isCorrective]) />
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.panel.columns.remaining') }}</span>
                                <x-money :amount="$invoice['remaining']" />
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.state') }}</span>
                                @unless ($isCorrective)
                                    <x-invoice.state-badge :state="$invoice['state']" />
                                @endunless
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.collected') }}</span>
                                <x-invoice.collection-badge :collected="$invoice['collected']" :derived="$isCorrective" />
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <span class="{{ $labelClass }}">{{ __('invoices.index.columns.delivery') }}</span>
                                <x-invoice.delivery-badge
                                    :status="$delivery['status'] ?? null"
                                    :is-copy="$delivery['isCopy'] ?? false"
                                    :failure-reason="$delivery['failureReason'] ?? null"
                                    :at="$delivery['at'] ?? null"
                                />
                            </flux:table.cell>

                            <flux:table.cell :class="$cellClass">
                                <x-invoice-row-actions :invoice-id="$invoice['id']" :state="$rowState" :can-send="$this->canSendInvoices">
                                    <span class="contents" data-test="invoice-row-actions-slot-{{ $invoice['id'] }}">
                                        @if ($this->canCollectInvoices && $invoice['state'] === 'live' && ! $invoice['collected'])
                                            @if ($rowState['canCollect'] ?? false)
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="banknotes"
                                                    wire:click="openCollectModal({{ \Illuminate\Support\Js::from($invoice['id']) }})"
                                                    class="cursor-pointer!"
                                                    data-test="collect-invoice-{{ $invoice['id'] }}"
                                                >
                                                    {{ __('invoices.panel.collect') }}
                                                </flux:button>
                                            @else
                                                <flux:tooltip :content="__($rowState['collectReasonKey'] ?? 'orders.detail.action_not_allowed')" class="cursor-not-allowed!">
                                                    <span class="inline-flex">
                                                        <flux:button size="sm" variant="ghost" icon="banknotes" disabled data-test="collect-invoice-{{ $invoice['id'] }}">
                                                            {{ __('invoices.panel.collect') }}
                                                        </flux:button>
                                                    </span>
                                                </flux:tooltip>
                                            @endif
                                        @endif

                                        @if ($this->canUndoCollections && $invoice['state'] === 'live' && $invoice['collected'])
                                            @if ($rowState['canUndo'] ?? false)
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="arrow-uturn-left"
                                                    wire:click="confirmUndoCollection({{ \Illuminate\Support\Js::from($invoice['id']) }})"
                                                    class="cursor-pointer!"
                                                    data-test="undo-invoice-{{ $invoice['id'] }}"
                                                >
                                                    {{ __('invoices.panel.undo') }}
                                                </flux:button>
                                            @else
                                                <flux:tooltip :content="__($rowState['undoReasonKey'] ?? 'orders.detail.action_not_allowed')" class="cursor-not-allowed!">
                                                    <span class="inline-flex">
                                                        <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" disabled data-test="undo-invoice-{{ $invoice['id'] }}">
                                                            {{ __('invoices.panel.undo') }}
                                                        </flux:button>
                                                    </span>
                                                </flux:tooltip>
                                            @endif
                                        @endif
                                    </span>
                                </x-invoice-row-actions>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            <div class="mt-4">
                {{ $this->invoices->links() }}
            </div>
        @elseif ($search !== '' || $type !== '' || $state !== '' || $collected !== '' || $issuedFrom !== '' || $issuedTo !== '')
            <div class="rounded-lg border border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="invoices-no-results">
                <flux:text>{{ __('invoices.index.no_results') }}</flux:text>
            </div>
        @else
            <div class="rounded-lg border border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="invoices-empty">
                <flux:text>{{ __('invoices.panel.empty') }}</flux:text>
            </div>
        @endif
    </div>

    {{-- The send dialog (same copy as the order detail). The inner content sits in @if so only one dismiss
         control exists, and the hooks are on that inner content, never on <flux:modal>. --}}
    @if ($this->canSendInvoices)
        <flux:modal name="send-invoice-modal" class="max-w-md md:min-w-md" wire:model="showSendConfirm" @close="cancelSend">
            @if ($showSendConfirm && $this->sendDialog)
                @php($dialog = $this->sendDialog)
                <div class="space-y-6" data-test="send-invoice-dialog">
                    <div class="space-y-2">
                        <flux:heading size="lg">{{ $dialog['number'] }}</flux:heading>
                        <flux:text>{{ __($dialog['resends'] ? 'orders.invoice_send.dialog_copy' : 'orders.invoice_send.dialog_original', ['email' => $dialog['recipientEmail']]) }}</flux:text>
                    </div>

                    <div class="flex justify-end gap-3">
                        <flux:button variant="outline" wire:click="cancelSend" data-test="send-invoice-dismiss">
                            {{ __('orders.invoice_send.dialog_dismiss') }}
                        </flux:button>
                        <flux:button
                            variant="primary"
                            wire:click="sendInvoice"
                            wire:loading.attr="disabled"
                            wire:target="sendInvoice"
                            data-test="send-invoice-confirm"
                        >
                            {{ __($dialog['resends'] ? 'invoices.panel.resend' : 'invoices.panel.send') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif

    @if ($this->canCollectInvoices)
        <x-invoice.collect-dialog
            :show="$showCollectModal"
            :invoice-number="$showCollectModal ? $this->dialogInvoiceNumber : ''"
            :methods="$showCollectModal ? $this->collectPaymentMethods : []"
            :types="\App\Enums\OrderPaymentType::cases()"
            :error="$collectError"
        />
    @endif

    @if ($this->canUndoCollections)
        <x-invoice.undo-collection-dialog :show="$showUndoDialog" :invoice-number="$showUndoDialog ? $this->dialogInvoiceNumber : ''" />
    @endif
</div>
