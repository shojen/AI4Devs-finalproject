{{--
    Story 0109b FD-9 -- the collection badge. Consumer contract: `collected` is a bool; `derived` is true for
    a corrective, whose collection follows the corrected invoice: the badge is then muted and carries the
    "follows the corrected invoice" tooltip. The label sits in the badge element itself (no inner wrapper).
--}}
@props(['collected', 'derived' => false])

@if ($derived)
    <flux:tooltip :content="__('invoices.panel.follows_corrected')">
        <flux:badge size="sm" color="zinc" {{ $attributes }}>{{ $collected ? __('invoices.badges.collected') : __('invoices.badges.not_collected') }}</flux:badge>
    </flux:tooltip>
@else
    <flux:badge size="sm" :color="$collected ? 'green' : 'amber'" {{ $attributes }}>{{ $collected ? __('invoices.badges.collected') : __('invoices.badges.not_collected') }}</flux:badge>
@endif
