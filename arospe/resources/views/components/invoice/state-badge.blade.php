{{--
    Story 0109b FD-9 -- the invoice state badge. Consumer contract: `state` is the string of a
    order-invoicing describer row (`live`, `voided` or `corrective`). Only a voided standard invoice shows a
    badge; a live standard invoice and a corrective render nothing.
--}}
@props(['state'])

@if ($state === 'voided')
    <flux:badge size="sm" color="red" {{ $attributes }}>{{ __('invoices.badges.voided') }}</flux:badge>
@endif
