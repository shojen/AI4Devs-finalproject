<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\CalculateTaxAmount;
use App\Actions\Orders\ToNumericString;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Refuses a line edit that would leave the order's billable amount (`total - refunded`) below what the customer already
 * paid (story 0108, FD-2, U-10): a validation error on `items` naming the collected amount. Equality is accepted. Runs on the
 * locked order, before any stock movement. Orders without invoices, with nothing collected, or cancelled are never refused.
 *
 * `uncoveredCollected()` is the same check for callers that must not throw (the tax resolvers, FD-3). Authorizes nothing.
 */
class AssertOrderEditKeepsCollectedCovered
{
    public function __construct(
        private readonly ComputeOrderInvoiceBalance $computeOrderInvoiceBalance,
        private readonly CalculateTaxAmount $calculateTaxAmount,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @param  numeric-string  $lineTotalDelta  The change of the order's subtotal: the line total added, minus the one removed, or new minus old.
     *
     * @throws ValidationException
     */
    public function __invoke(Order $lockedOrder, string $lineTotalDelta): void
    {
        $subtotal = bcadd(($this->toNumericString)((string) $lockedOrder->subtotal), $lineTotalDelta, 2);
        $taxAmount = ($this->calculateTaxAmount)(
            $subtotal,
            $lockedOrder->tax_rate !== null ? ($this->toNumericString)((string) $lockedOrder->tax_rate) : null,
        );
        $total = bcadd(bcadd($subtotal, $taxAmount, 2), ($this->toNumericString)((string) $lockedOrder->shipping_amount), 2);

        $this->assertTotalCovered($lockedOrder, $total);
    }

    /**
     * The final check of a line edit, on the total the recalculation really computed from the lines (S-2): the early
     * delta-based prediction can drift from it when the stored subtotal is stale.
     *
     * @param  numeric-string  $recomputedTotal
     *
     * @throws ValidationException
     */
    public function assertTotalCovered(Order $lockedOrder, string $recomputedTotal): void
    {
        $collected = $this->uncoveredCollected($lockedOrder, $recomputedTotal);

        if ($collected !== null) {
            throw ValidationException::withMessages([
                'items' => [__('orders.edit.below_collected', ['collected' => $collected])],
            ]);
        }
    }

    /**
     * The collected amount when an order total of `$newTotal` would leave the billable below it, otherwise null.
     *
     * @param  numeric-string  $newTotal
     * @return numeric-string|null
     *
     * @throws LogicException
     */
    public function uncoveredCollected(Order $lockedOrder, string $newTotal): ?string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The collected amount must be checked inside the transaction that locked the order.');
        }

        if ($lockedOrder->status === OrderStatus::Cancelled) {
            return null;
        }

        $balance = ($this->computeOrderInvoiceBalance)($lockedOrder);

        if ($balance['isLegacy'] || bccomp($balance['netCollected'], '0.00', 2) <= 0) {
            return null;
        }

        $collected = $balance['netCollected'];
        $newBillable = bcsub($newTotal, ($this->toNumericString)((string) $lockedOrder->refunded_amount), 2);

        return bccomp($newBillable, $collected, 2) < 0 ? $collected : null;
    }
}
