<?php

namespace App\Enums;

enum PaymentMethodCode: string
{
    case BankTransfer = 'bank_transfer';

    public function label(): string
    {
        return __('payment-methods.names.'.$this->value);
    }

    /**
     * The payment type a collection recorded with this method defaults to (story 0109b). Exhaustive on
     * purpose: a new case fails static analysis until it is mapped.
     */
    public function defaultPaymentType(): OrderPaymentType
    {
        return match ($this) {
            self::BankTransfer => OrderPaymentType::Transfer,
        };
    }
}
