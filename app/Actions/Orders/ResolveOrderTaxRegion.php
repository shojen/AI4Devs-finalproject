<?php

namespace App\Actions\Orders;

use App\Actions\Invoices\AfterOrderTotalsChanged;
use App\Actions\Invoices\AssertOrderEditKeepsCollectedCovered;
use App\Concerns\ResolvesSalesRegionFromAddress;
use App\Enums\ProductType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SalesRegion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Story 0053 -- resolves an order's tax Sales Region from its OWN frozen shipping address, for
 * orders whose line items are all physical (PRD §3.2), snapshots `tax_rate`, and derives
 * `tax_amount` / `total` in the same write (D-13). Invoked explicitly by the caller after
 * `CreateOrder` returns (D-8); returns void, so a caller re-reads `$order->fresh()`.
 *
 * Deliberately authorizes NOTHING (D-11): system-triggered resolution on the already-authorized
 * success path of `CreateOrder`, callable from a queued job with no acting user. Deliberately
 * does NOT call `ResolveProductTaxRate` (D-1): that resolver answers a per-product display
 * question; an order's tax is destination-based and resolved once per order.
 *
 * Idempotent (D-10): an order that already has a `sales_region_id` is left alone, so a re-run
 * against a changed catalog never re-snapshots a new rate onto an old order.
 *
 * Story 0108 (FD-3): the whole resolution runs in one transaction on the order locked FOR UPDATE and recomputed from
 * the locked row, never from the instance handed in. When the resolved totals would leave the billable below what is
 * already collected nothing new is written and the order is flagged `tax_total_below_collected` (no exception);
 * otherwise the write is followed by the shared AfterOrderTotalsChanged hook, which marks the invoices out of date only
 * when the tax or the total really changed.
 *
 * A caller resolving many orders should eager-load `Order::with('items.product')` up front;
 * this action uses `loadMissing()` so it then pays no second query.
 */
class ResolveOrderTaxRegion
{
    use ResolvesSalesRegionFromAddress;

    public const REASON_TAX_TOTAL_BELOW_COLLECTED = 'tax_total_below_collected';

    public function __construct(
        private readonly ToNumericString $toNumericString,
        private readonly CalculateTaxAmount $calculateTaxAmount,
        private readonly AssertWithinColumnCeiling $assertWithinColumnCeiling,
        private readonly AssertOrderEditKeepsCollectedCovered $assertOrderEditKeepsCollectedCovered,
        private readonly AfterOrderTotalsChanged $afterOrderTotalsChanged,
    ) {}

    public function __invoke(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $lockedOrder = Order::query()->whereKey($order->getKey())->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Order::class, [$order->getKey()]);

            $this->resolve($lockedOrder);
        });
    }

    private function resolve(Order $order): void
    {
        if ($order->sales_region_id !== null) {
            return;
        }

        $order->loadMissing('items.product');

        $physical = 0;
        $virtual = 0;
        $unresolvable = false;

        /** @var OrderItem $item */
        foreach ($order->items as $item) {
            match ($item->product?->type) {
                ProductType::Physical => $physical++,
                ProductType::Virtual => $virtual++,
                null => $unresolvable = true,
            };
        }

        // An order with no line items has no product type to classify; it is not this story's.
        if ($physical + $virtual === 0 && ! $unresolvable) {
            return;
        }

        // All virtual is story 0054's: write nothing, flag included, so a defer stays
        // distinguishable from a flagged ambiguity (D-2).
        if ($virtual > 0 && $physical === 0 && ! $unresolvable) {
            return;
        }

        // Mixed, or a line item whose product row is gone (D-2, D-3): resolved by neither
        // story, so record it for a human rather than guess.
        if ($virtual > 0 || $unresolvable) {
            $order->forceFill(['flagged_for_review' => true])->save();

            return;
        }

        $region = $this->resolveSalesRegionFromAddress($order->shipping_country, $order->shipping_postal_code);
        $flag = false;

        if ($region === null || ! $region->is_active || $region->children()->exists()) {
            $region = $this->defaultRegion();
            $flag = true;
        }

        $taxRate = $region->rate;

        // The region is known and its rate is not (D-6 case 5): record the region, keep the
        // rate null and ask for review.
        if ($taxRate === null) {
            $flag = true;
        }

        $subtotal = ($this->toNumericString)((string) $order->subtotal);
        $taxAmount = ($this->calculateTaxAmount)(
            $subtotal,
            $taxRate !== null ? ($this->toNumericString)($taxRate) : null,
        );
        $total = bcadd(
            bcadd($subtotal, $taxAmount, 2),
            ($this->toNumericString)((string) $order->shipping_amount),
            2
        );

        ($this->assertWithinColumnCeiling)($total, 'items');

        if (($this->assertOrderEditKeepsCollectedCovered)->uncoveredCollected($order, $total) !== null) {
            $order->forceFill([
                'flagged_for_review' => true,
                'flag_reason' => $order->flag_reason ?? self::REASON_TAX_TOTAL_BELOW_COLLECTED,
            ])->save();

            return;
        }

        $contentChanged = bccomp($taxAmount, ($this->toNumericString)((string) $order->tax_amount), 2) !== 0
            || bccomp($total, ($this->toNumericString)((string) $order->total), 2) !== 0;

        $attributes = [
            'sales_region_id' => $region->id,
            'tax_rate' => $taxRate,
            'tax_amount' => $taxAmount,
            'total' => $total,
        ];

        if ($flag) {
            $attributes['flagged_for_review'] = true;
        }

        $order->forceFill($attributes)->save();

        ($this->afterOrderTotalsChanged)($order, $contentChanged);
    }

    /**
     * The row carrying `is_default`, resolved by that column and never by
     * `SalesRegionSeeder::DEFAULT_SLUG`: an administrator may move the default (D-6).
     */
    private function defaultRegion(): SalesRegion
    {
        return SalesRegion::query()->where('is_default', true)->first()
            ?? throw new RuntimeException('The Sales Region catalog has no default entry; cannot resolve an order\'s tax region.');
    }
}
