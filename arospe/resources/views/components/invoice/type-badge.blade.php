{{--
    Story 0109b FD-9 -- the invoice type badge shared by the order detail panel and Billing (0110).
    Consumer contract: `type` is an App\Enums\InvoiceType (an order-invoicing describer row's `type`, or the same
    enum from a model). Prints escaped text only; hooks, if any, are the caller's attributes.
--}}
@props(['type'])

<flux:badge size="sm" :color="$type === \App\Enums\InvoiceType::Corrective ? 'purple' : 'zinc'" {{ $attributes }}>{{ __('invoices.badges.'.($type === \App\Enums\InvoiceType::Corrective ? 'corrective' : 'standard')) }}</flux:badge>
