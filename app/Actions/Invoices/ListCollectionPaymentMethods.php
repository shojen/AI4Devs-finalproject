<?php

namespace App\Actions\Invoices;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Enums\OrderPaymentType;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The payment methods the collect dialogs offer (story 0109b, FD-3). Gated by `invoices.collect` through the
 * refusal-logging wrapper. `payment_methods` has no active flag today, so every method is listed; this class
 * is the one place an active filter goes when story 0106 FD-6's inactive state is introduced.
 */
class ListCollectionPaymentMethods
{
    public function __construct(private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt) {}

    /**
     * @return list<array{id: string, name: string, code: string, defaultType: ?OrderPaymentType}>
     *
     * @throws AuthorizationException
     */
    public function __invoke(): array
    {
        $this->logRefusedPrivilegedAttempt->authorize('collect', Invoice::class);

        /** @var list<array{id: string, name: string, code: string, defaultType: ?OrderPaymentType}> $rows */
        $rows = PaymentMethod::query()
            ->orderBy('code')
            ->get()
            ->map(fn (PaymentMethod $method): array => [
                'id' => (string) $method->getKey(),
                'name' => $method->code->label(),
                'code' => $method->code->value,
                'defaultType' => $method->code->defaultPaymentType(),
            ])
            ->values()
            ->all();

        return $rows;
    }
}
