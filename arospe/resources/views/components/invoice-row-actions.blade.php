{{--
    Story 0110 -- the actions of one Billing row (table row and stacked card share it): Download always
    (a plain link, no Livewire request), Send only for an `invoices.send` holder (disabled with the
    describer's reason as tooltip when blocked) and an empty slot that story 0110a fills with collect
    and undo. `$state` is the row's entry in the Billing component's `rowStates`: the availability
    rules never live here (FD-8).
--}}
@props(['invoiceId', 'state' => null, 'canSend' => false])

@php
    $lastDelivery = $state['lastDelivery'] ?? null;
    $resends = $lastDelivery !== null && $lastDelivery['status'] !== \App\Enums\InvoiceDeliveryStatus::Failed;
    $sendLabel = __($resends ? 'invoices.panel.resend' : 'invoices.panel.send');
@endphp

<div class="flex flex-wrap items-center gap-2">
    <flux:button
        size="sm"
        variant="ghost"
        icon="arrow-down-tray"
        :href="route('invoices.download', $invoiceId)"
        target="_blank"
        data-test="download-invoice-{{ $invoiceId }}"
    >
        {{ __('invoices.panel.download') }}
    </flux:button>

    @if ($canSend)
        @if ($state['canSend'] ?? false)
            {{-- Js::from(): the dynamic attribute set keeps Flux from pre-compiling this button, so a bare @js() would reach the browser verbatim. --}}
            <flux:button
                size="sm"
                variant="ghost"
                icon="paper-airplane"
                wire:click="confirmSendInvoice({{ \Illuminate\Support\Js::from($invoiceId) }})"
                class="cursor-pointer!"
                data-test="send-invoice-{{ $invoiceId }}"
            >
                {{ $sendLabel }}
            </flux:button>
        @else
            <flux:tooltip :content="__($state['sendReasonKey'] ?? 'invoices.errors.nothing_to_send', ['max' => config('invoicing.delivery.max_attachments')])" class="cursor-not-allowed!">
                <span class="inline-flex">
                    <flux:button size="sm" variant="ghost" icon="paper-airplane" disabled data-test="send-invoice-{{ $invoiceId }}">
                        {{ $sendLabel }}
                    </flux:button>
                </span>
            </flux:tooltip>
        @endif
    @endif

    {{ $slot }}
</div>
