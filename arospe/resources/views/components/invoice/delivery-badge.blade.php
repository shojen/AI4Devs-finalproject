{{--
    Story 0109b FD-9 -- the last-delivery badge. Consumer contract: `status` is an
    App\Enums\InvoiceDeliveryStatus or null (no delivery: prints a dash); `isCopy` marks a copy; `failureReason`
    is shown in a tooltip of a failed delivery only; `at` (CarbonInterface) gives a queued delivery its age.
    It never receives the recipient e-mail: that address is for `invoices.send` holders and stays in the
    send dialogs (0109a Phase 4 F-2).
--}}
@props(['status', 'isCopy' => false, 'failureReason' => null, 'at' => null])

@php
    $queued = $status === \App\Enums\InvoiceDeliveryStatus::Queued;
    $sent = $status === \App\Enums\InvoiceDeliveryStatus::Sent;
    $failed = $status === \App\Enums\InvoiceDeliveryStatus::Failed;
@endphp

@if ($status === null)
    <flux:text {{ $attributes }}>—</flux:text>
@else
    <span class="inline-flex flex-wrap items-center gap-1" {{ $attributes }}>
        @if ($failed && filled($failureReason))
            <flux:tooltip :content="$failureReason">
                <flux:badge size="sm" color="red">{{ __('invoices.badges.failed') }}</flux:badge>
            </flux:tooltip>
        @elseif ($failed)
            <flux:badge size="sm" color="red">{{ __('invoices.badges.failed') }}</flux:badge>
        @elseif ($sent)
            <flux:badge size="sm" color="green">{{ __('invoices.badges.sent') }}</flux:badge>
        @else
            <flux:badge size="sm" color="zinc">{{ trim(__('invoices.badges.queued', ['age' => $at?->diffForHumans(null, true, true) ?? ''])) }}</flux:badge>
        @endif

        @if ($isCopy)
            <flux:badge size="sm" color="sky">{{ __('invoices.badges.copy') }}</flux:badge>
        @endif
    </span>
@endif
