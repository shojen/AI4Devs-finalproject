<?php

namespace Tests\Support\Invoices;

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Actions\Orders\CalculateTaxAmount;
use App\Actions\Orders\RemoveOrderItem;
use App\Actions\Orders\UpdateOrderItemQuantity;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Story 0108 -- shared fixtures of the regeneration tests. Orders and invoices come from `Correcting` (the real issuing and
 * collecting actions); `edit()` writes the edited state straight into the rows, so the regeneration tests do not depend on
 * the line-edit actions (those have their own tests). Money is always a string. The caller has seeded the permission catalog.
 */
final class Regenerating
{
    /**
     * Seeded languages, default store language `en`, frozen clock and complete issuer settings.
     */
    public static function prepare(): void
    {
        Correcting::prepare();
    }

    /**
     * Sign in a user who may regenerate in the general case (`invoices.create` and `invoices.collect`), or the given permissions.
     */
    public static function regenerator(string ...$permissions): User
    {
        return Numbering::actingWith(...($permissions === [] ? ['invoices.create', 'invoices.collect'] : $permissions));
    }

    /**
     * Move the order's goods (its first line) to a new value, recompute tax and total from the order's own rate and shipping,
     * and mark its invoices out of date (unless told not to). What a line edit would have persisted, minus the actions.
     */
    public static function edit(Order $order, string $newGoods, bool $markOutOfDate = true): Order
    {
        $fresh = $order->fresh();
        $line = Correcting::line($order);
        $quantity = max(1, (int) $line->quantity);

        $line->forceFill(['unit_price' => bcdiv($newGoods, (string) $quantity, 2), 'line_total' => $newGoods])->save();

        $tax = app(CalculateTaxAmount::class)($newGoods, $fresh->tax_rate !== null ? (string) $fresh->tax_rate : null);

        $fresh->forceFill([
            'subtotal' => $newGoods,
            'tax_amount' => $tax,
            'total' => bcadd(bcadd($newGoods, $tax, 2), (string) $fresh->shipping_amount, 2),
            'invoice_out_of_date_at' => $markOutOfDate ? now() : null,
        ])->save();

        return $fresh->fresh();
    }

    /**
     * The owner's worked example (U-10): an order of 1000.00, invoice F1 of 600.00 collected and F2 of 400.00 not, edited down
     * to 800.00 and marked out of date.
     *
     * @return array{0: Order, 1: Invoice, 2: Invoice}
     */
    public static function workedExample(): array
    {
        $order = Correcting::order();
        $first = Correcting::invoice($order, '600.00', true);
        $second = Correcting::invoice($order, '400.00');

        return [self::edit($order, '800.00'), $first, $second];
    }

    /**
     * Regenerate through the real action (the order is re-read from the database, as a screen would hand it over).
     */
    public static function run(Order $order): Order
    {
        return app(RegenerateOrderInvoices::class)($order->fresh());
    }

    /**
     * The order's standard invoices, in number order.
     *
     * @return Collection<int, Invoice>
     */
    public static function standards(Order $order): Collection
    {
        return Invoice::query()->where('order_id', $order->getKey())->where('type', InvoiceType::Standard)
            ->with('lines')->orderBy('sequence_number')->orderBy('id')->get();
    }

    /**
     * The standard invoices that were not there before, in number order.
     *
     * @param  list<Invoice>  $originals
     * @return Collection<int, Invoice>
     */
    public static function issued(Order $order, array $originals): Collection
    {
        $ids = array_map(fn (Invoice $invoice): string => $invoice->id, $originals);

        return self::standards($order)->reject(fn (Invoice $invoice): bool => in_array($invoice->id, $ids, true))->values();
    }

    /**
     * Set the collection record of an already collected invoice (date, type, optional null method).
     */
    public static function recollect(Invoice $invoice, string $at, ?string $type, bool $withMethod = true): Invoice
    {
        $invoice->forceFill([
            'collected_at' => Numbering::at($at),
            'collection_type' => $type,
            'collection_payment_method_id' => $withMethod ? Collecting::method()->id : null,
        ])->save();

        return $invoice->fresh();
    }

    /**
     * The live standard invoices of the order (not voided).
     *
     * @return Collection<int, Invoice>
     */
    public static function live(Order $order): Collection
    {
        return self::standards($order)->filter(fn (Invoice $invoice): bool => $invoice->voided_at === null)->values();
    }

    /**
     * An invoiced order, 600.00 of it collected (invoice of 600.00 collected, nothing else invoiced), that one line edit
     * (`update`: the quantity of its "Units" line is lowered; `remove`: its "Extra" line is removed) brings to the target subtotal,
     * to the cent. `$refunded` is stored on the order after the invoice is issued (the refund's own paths are not under test).
     *
     * @param  'update'|'remove'  $action
     * @return array{order: Order, apply: callable(): mixed}
     */
    public static function collectedOrderEditedTo(string $action, ?string $taxRate, string $refunded, string $targetSubtotal): array
    {
        $whole = (int) bcdiv($targetSubtotal, '1', 0);
        $fraction = bcsub($targetSubtotal, (string) $whole, 2);
        [$fixed, $units] = bccomp($fraction, '0.00', 2) === 0 ? ['1.00', $whole - 1] : [$fraction, $whole];

        $lines = $action === 'update'
            ? [['Fixed', 'FIX-1', 1, $fixed], ['Units', 'UNT-1', $units + 400, '1.00']]
            : [['Fixed', 'FIX-1', 1, $fixed], ['Units', 'UNT-1', $units, '1.00'], ['Extra', 'EXT-1', 400, '1.00']];

        $order = Correcting::order($lines, $taxRate);
        Correcting::invoice($order, '600.00', true);

        if (bccomp($refunded, '0.00', 2) > 0) {
            $order->fresh()->forceFill(['refunded_amount' => $refunded, 'payment_status' => PaymentStatus::PartiallyRefunded])->save();
        }

        $apply = $action === 'update'
            ? fn () => app(UpdateOrderItemQuantity::class)($order->fresh(), Correcting::line($order, 1)->id, $units, true)
            : fn () => app(RemoveOrderItem::class)($order->fresh(), Correcting::line($order, 2)->id, true);

        return ['order' => $order->fresh(), 'apply' => $apply];
    }

    /**
     * Every product's stock, for "no stock moved" assertions.
     *
     * @return array<string, int>
     */
    public static function stock(): array
    {
        return Product::query()->orderBy('id')->pluck('stock', 'id')->all();
    }
}
