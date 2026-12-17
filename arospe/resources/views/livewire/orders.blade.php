<?php
/**
 * View for App\Livewire\Orders\Index (story 0055). Flat path, not orders/index.blade.php --
 * Livewire's Finder strips a trailing ".index" segment for an Index component in a subfolder, the
 * same exception Users\Index / Customers\Index already rely on; see
 * docs/conventions/naming/livewire-components-and-views.md#exception-a-component-named-index-resolves-to-its-parent-folders-name.
 * Its sibling Orders\Show resolves NESTED (orders/show.blade.php): the two live at different
 * depths, which is expected rather than a mistake.
 *
 * Two writes (stories 0085, 0109a: the send-invoice button and dialog follow the same pattern): a per-row "Mark as paid" button, shown only when the row's server-built
 * `canMarkPaid` is true (hidden, never disabled), and one page-level confirm dialog. Everything else is
 * read-only: seven columns, an explicit empty state and NO create control (D-13 -- an order-creation
 * form is a materially larger surface, backlogged). The needs-attention marker is an inline icon
 * beside the order number, not an eighth column that would be empty on almost every row; its copy
 * reads "needs attention", never "error" (D-15). The detail action is a plain :href link, not a
 * wire:click -- a navigation needs no @js() and no server round trip, and it renders enabled for
 * every actor who can see the list at all, since orders.show gates on the same `orders.view`.
 */
?>
<div class="w-full">
    <x-slot:heading>{{ __('topbar.orders.title') }}</x-slot:heading>
    <x-slot:subheading>{{ __('topbar.orders.subtitle') }}</x-slot:subheading>

    <div>
        <flux:subheading>
            {{ $this->ordersSummary }}
        </flux:subheading>
    </div>

    <div class="mt-6">
        @if (count($this->orders) > 0)
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('orders.index.columns.order') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.customer') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.status') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.payment') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.total') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.placed') }}</flux:table.column>
                    <flux:table.column>{{ __('orders.index.columns.actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->orders as $order)
                        <flux:table.row :key="$order['id']" data-test="order-row-{{ $order['id'] }}">
                            <flux:table.cell>
                                <div class="flex items-center gap-2">
                                    <span class="font-medium text-zinc-800 dark:text-white">{{ $order['orderNumber'] }}</span>

                                    @if ($order['isFlagged'])
                                        <flux:tooltip :content="$order['flagReasonLabel']">
                                            <span
                                                class="inline-flex"
                                                role="img"
                                                tabindex="0"
                                                aria-label="{{ __('orders.index.flagged') }}"
                                                data-test="order-flagged-{{ $order['id'] }}"
                                            >
                                                <flux:icon.exclamation-triangle variant="mini" class="size-4 text-amber-500" />
                                            </span>
                                        </flux:tooltip>
                                    @endif
                                </div>
                            </flux:table.cell>

                            <flux:table.cell>
                                @if ($order['customerLinkable'])
                                    <a
                                        href="{{ route('customers.show', $order['customerId']) }}"
                                        wire:navigate
                                        class="hover:underline"
                                        data-test="order-customer-{{ $order['id'] }}"
                                    >{{ $order['customerName'] }}</a>
                                @else
                                    <span data-test="order-customer-{{ $order['id'] }}">{{ $order['customerName'] }}</span>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell>
                                <x-order-status-badge :status="$order['status']" />
                            </flux:table.cell>

                            <flux:table.cell>
                                <flux:badge
                                    :color="match ($order['paymentStatus']) {
                                        'pending_payment' => 'amber',
                                        'partially_paid' => 'orange',
                                        'paid' => 'lime',
                                        'partially_refunded' => 'blue',
                                        'refunded' => 'zinc',
                                        default => 'zinc',
                                    }"
                                >
                                    {{ $order['paymentStatusLabel'] }}
                                </flux:badge>
                            </flux:table.cell>

                            <flux:table.cell><x-money :amount="$order['total']" /></flux:table.cell>

                            <flux:table.cell>{{ $order['createdAt'] }}</flux:table.cell>

                            <flux:table.cell>
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:button
                                        variant="ghost"
                                        size="sm"
                                        icon="eye"
                                        aria-label="{{ __('orders.index.view_order', ['number' => $order['orderNumber']]) }}"
                                        data-test="view-order-{{ $order['id'] }}"
                                        :href="route('orders.show', $order['id'])"
                                        wire:navigate
                                        class="cursor-pointer!"
                                    />

                                    @if ($order['canMarkPaid'])
                                        <flux:button
                                            variant="ghost"
                                            size="sm"
                                            icon="banknotes"
                                            data-test="mark-as-paid-{{ $order['id'] }}"
                                            wire:click="confirmMarkAsPaid(@js($order['id']))"
                                            class="cursor-pointer!"
                                        >
                                            {{ __('orders.payment.action') }}
                                            <span class="sr-only">{{ $order['orderNumber'] }}</span>
                                        </flux:button>
                                    @endif

                                    @if ($this->canSendInvoices)
                                        @php
                                            $sendMode = $order['invoiceSend']['mode'];
                                            $sendReason = $order['invoiceSend']['reasonKey'];
                                            $sendBlockedKey = $sendReason ?? ($sendMode === 'none' ? 'invoices.errors.nothing_to_send' : null);
                                            $needsCreate = $sendMode === 'issue_and_send' && ! $this->canCreateInvoices;
                                            $sendLabel = __('orders.invoice_send.'.($sendMode === 'none' ? 'send' : $sendMode));
                                            $sendIcon = match ($sendMode) {
                                                'issue_and_send' => 'document-plus',
                                                'resend' => 'arrow-path',
                                                default => 'paper-airplane',
                                            };
                                        @endphp

                                        @if ($sendBlockedKey !== null || $needsCreate)
                                            <flux:tooltip :content="$sendBlockedKey === null ? __('orders.invoice_send.needs_create') : __($sendBlockedKey, ['max' => config('invoicing.delivery.max_attachments')])">
                                                <span class="inline-flex">
                                                    <flux:button
                                                        variant="ghost"
                                                        size="sm"
                                                        :icon="$sendIcon"
                                                        disabled
                                                        data-test="send-invoice-{{ $order['id'] }}"
                                                    >
                                                        {{ $sendLabel }}
                                                        <span class="sr-only">{{ $order['orderNumber'] }}</span>
                                                    </flux:button>
                                                </span>
                                            </flux:tooltip>
                                        @else
                                            {{-- The dynamic :icon keeps Flux from pre-compiling this button, so a bare @js() would reach
                                                 the browser verbatim; Js::from() is the same encoder @js() calls (Htmlable, not re-escaped). --}}
                                            <flux:button
                                                variant="ghost"
                                                size="sm"
                                                :icon="$sendIcon"
                                                data-test="send-invoice-{{ $order['id'] }}"
                                                wire:click="confirmSendInvoices({{ \Illuminate\Support\Js::from($order['id']) }})"
                                                class="cursor-pointer!"
                                            >
                                                {{ $sendLabel }}
                                                <span class="sr-only">{{ $order['orderNumber'] }}</span>
                                            </flux:button>
                                        @endif
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @else
            <div class="p-8 text-center border rounded-lg border-zinc-200 dark:border-zinc-700">
                <flux:text>{{ __('orders.index.empty') }}</flux:text>
            </div>
        @endif
    </div>

    {{-- One page-level dialog, always in the DOM (outside the empty-state branch). The slot is
         evaluated eagerly by Blade even while the dialog is closed, so it has its own guard. --}}
    <x-confirm-dialog
        :show="$showMarkPaidConfirm"
        model="showMarkPaidConfirm"
        :heading="__('orders.payment.dialog_heading')"
        :body="__('orders.payment.dialog_body_collect', ['number' => $this->confirmingPaidRow['orderNumber'] ?? ''])"
        :confirm-label="__('orders.payment.dialog_confirm')"
        :dismiss-label="__('orders.payment.dialog_dismiss')"
        confirm-action="markAsPaid"
        dismiss-action="dismissMarkAsPaid"
        test-prefix="mark-as-paid"
    >
        @if ($this->confirmingPaidRow)
            <dl class="flex items-center justify-between gap-4">
                <dt>{{ __('orders.payment.dialog_amount_due') }}</dt>
                <dd class="font-semibold"><x-money :amount="$this->confirmingPaidRow['debt']" /></dd>
            </dl>
            @if ($this->confirmingPaidRow['needsInvoice'])
                <flux:text data-test="mark-as-paid-issue-notice">{{ __('orders.payment.dialog_issue_notice') }}</flux:text>
            @endif
        @endif
    </x-confirm-dialog>

    {{-- Story 0109a: the send-invoice dialog. Own markup (not <x-confirm-dialog>) because the browser
         hooks are fixed as send-invoice-dialog / -confirm / -dismiss. Same two Flux rules: the inner
         content sits in @if so only one dismiss control exists, and the hooks are on that inner content. --}}
    <flux:modal name="send-invoice-modal" class="max-w-md md:min-w-md" wire:model="showSendConfirm" @close="dismissSendInvoices">
        @if ($showSendConfirm && $this->confirmingSendRow)
            @php($sendRow = $this->confirmingSendRow)
            <div class="space-y-6" data-test="send-invoice-dialog">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ __('orders.invoice_send.dialog_title', ['number' => $sendRow['orderNumber']]) }}</flux:heading>
                    <flux:text>
                        @if ($sendRow['invoiceSend']['mode'] === 'issue_and_send')
                            {{ __('orders.invoice_send.dialog_issue', ['amount' => '€ '.$sendRow['issueAmount'], 'email' => $sendRow['recipientEmail']]) }}
                        @elseif ($sendRow['invoiceSend']['mode'] === 'resend')
                            {{ __('orders.invoice_send.dialog_copy', ['email' => $sendRow['recipientEmail']]) }}
                        @else
                            {{ __('orders.invoice_send.dialog_original', ['email' => $sendRow['recipientEmail']]) }}
                        @endif
                    </flux:text>
                    @if ($sendRow['attachmentCount'] > 1)
                        <flux:text>{{ __('orders.invoice_send.dialog_count', ['count' => $sendRow['attachmentCount']]) }}</flux:text>
                    @endif
                </div>

                <div class="flex gap-3 justify-end">
                    <flux:button variant="outline" wire:click="dismissSendInvoices" data-test="send-invoice-dismiss">
                        {{ __('orders.invoice_send.dialog_dismiss') }}
                    </flux:button>
                    <flux:button
                        variant="primary"
                        wire:click="sendInvoices"
                        wire:loading.attr="disabled"
                        wire:target="sendInvoices"
                        data-test="send-invoice-confirm"
                    >
                        {{ $sendRow['invoiceSend']['mode'] === 'issue_and_send' ? __('orders.invoice_send.issue_and_send') : ($sendRow['invoiceSend']['mode'] === 'resend' ? __('orders.invoice_send.resend') : __('orders.invoice_send.send')) }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
