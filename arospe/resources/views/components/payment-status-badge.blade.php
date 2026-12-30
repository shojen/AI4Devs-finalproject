{{--
    Story 0115 -- the payment status badge shared by the orders list, the order detail, the dashboard
    and the customer report. Takes the status string value. An unknown value must not throw: it renders
    a zinc badge with the escaped raw string, never a lang key.
--}}
@props(['status'])
@php($case = \App\Enums\PaymentStatus::tryFrom($status))
<flux:badge
    {{ $attributes }}
    :color="match ($case) {
        \App\Enums\PaymentStatus::PendingPayment => 'amber',
        \App\Enums\PaymentStatus::PartiallyPaid => 'orange',
        \App\Enums\PaymentStatus::Paid => 'lime',
        \App\Enums\PaymentStatus::PartiallyRefunded => 'blue',
        \App\Enums\PaymentStatus::Refunded => 'zinc',
        default => 'zinc',
    }"
>
    {{ $case === null ? $status : __('orders.payment_statuses.'.$case->value) }}
</flux:badge>
