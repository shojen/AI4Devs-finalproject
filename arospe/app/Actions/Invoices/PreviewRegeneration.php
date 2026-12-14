<?php

namespace App\Actions\Invoices;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The read-only preview of a regeneration (story 0108, FD-5, FD-6): exactly the PlanRegeneration the action will execute,
 * for the order as stored. Needs `invoices.view` (a refusal is logged against the order) and writes nothing, takes no lock.
 */
class PreviewRegeneration
{
    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
        private readonly PlanRegeneration $planRegeneration,
    ) {}

    /**
     * @return array{liveInvoiceCount: int, voidedTotal: numeric-string, collected: numeric-string, billable: numeric-string, newCollectedAmount: numeric-string, newUncollectedAmount: numeric-string, requiresCollect: bool, blockedReasonKey: ?string}
     *
     * @throws AuthorizationException
     */
    public function __invoke(Order $order): array
    {
        $this->logRefusedPrivilegedAttempt->authorize('view', app(Invoice::class), targetType: 'order', targetId: $order->getKey());

        return ($this->planRegeneration)(Order::query()->whereKey($order->getKey())->firstOrFail());
    }
}
