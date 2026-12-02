<?php

namespace Tests\Support\Invoices;

use App\Actions\Invoices\ApplyInvoiceCollection;
use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Actions\Invoices\IssueInvoiceForOrder;
use App\Actions\Orders\CancelOrder;
use App\Actions\Orders\RecordRefund;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Orders\Shortcut;

/**
 * Story 0107 -- shared fixtures of the corrective-invoice tests. Orders are built by `Invoicing::order()`
 * (one line of 10 units at 100.00 = 1000.00 unless told otherwise), invoices are issued through the real
 * `IssueInvoiceForOrder` (one minute apart, so "newest first" is unambiguous) and collected through the real
 * `ApplyInvoiceCollection`; refunds and cancellations call the real actions. Money is always a string.
 * The caller has seeded the permission catalog.
 */
final class Correcting
{
    /**
     * Seeded languages, default store language `en`, frozen clock (2026-06-15) and complete issuer settings.
     */
    public static function prepare(): void
    {
        Shortcut::prepare();
    }

    /**
     * Sign in a user who may refund (and nothing else).
     */
    public static function refunder(): User
    {
        return Numbering::actingWith('orders.refund');
    }

    /**
     * Sign in a user who may cancel (`orders.edit` and `orders.refund`).
     */
    public static function canceller(): User
    {
        return Numbering::actingWith('orders.edit', 'orders.refund');
    }

    /**
     * Make a factory `paid()` order coherent once its lines exist (the factory runs before they are added): the order's
     * subtotal and total become the lines' value and the collected amount what a legacy paid order carries
     * (the total less what was refunded), so the story 0107 refund cap (FD-7) has goods to work against.
     */
    public static function settleLegacyGoods(Order $order): Order
    {
        $goods = '0.00';

        foreach ($order->items()->get() as $item) {
            $goods = bcadd($goods, bcmul((string) $item->unit_price, (string) $item->quantity, 2), 2);
        }

        $total = bcadd($goods, (string) $order->shipping_amount, 2);

        $order->forceFill([
            'subtotal' => $goods,
            'total' => $total,
            'collected_amount' => bcsub($total, (string) ($order->refunded_amount ?? '0.00'), 2),
        ])->save();

        return $order;
    }

    /**
     * An order of 1000.00 of goods by default (one line, 10 x 100.00), no shipping, tax rate null.
     *
     * @param  list<array{0: string, 1: string, 2: int, 3: string}>|null  $lines
     * @param  array<string, mixed>  $overrides
     */
    public static function order(?array $lines = null, ?string $taxRate = null, string $shipping = '0.00', array $overrides = []): Order
    {
        return Invoicing::order($lines ?? [['Ceramic mug', 'MUG-1', 10, '100.00']], $taxRate, $shipping, $overrides);
    }

    /**
     * Issue a standard invoice (the whole remainder when `$amount` is null, itemised) one minute after the last one.
     */
    public static function invoice(Order $order, ?string $amount = null, bool $collected = false, ?User $actor = null): Invoice
    {
        test()->travel(1)->minutes();

        $invoice = app(IssueInvoiceForOrder::class)($order->fresh(), $amount, $actor ?? User::factory()->create());

        if ($collected) {
            self::collect($order, $invoice);
        }

        return $invoice->fresh();
    }

    /**
     * Collect invoices the way the collection actions do: order lock, invoices lock, `ApplyInvoiceCollection`.
     */
    public static function collect(Order $order, Invoice ...$invoices): void
    {
        DB::transaction(function () use ($order, $invoices): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $rows = Invoice::query()->whereIn('id', array_map(fn (Invoice $invoice): string => $invoice->id, $invoices))->orderBy('id')->lockForUpdate()->get()->all();

            app(ApplyInvoiceCollection::class)($locked, $rows, Collecting::method(), OrderPaymentType::Transfer, User::factory()->create());
        });
    }

    /**
     * The order's n-th line (0-based, by creation).
     */
    public static function line(Order $order, int $index = 0): OrderItem
    {
        return OrderItem::query()->where('order_id', $order->getKey())->orderBy('id')->get()->values()->get($index);
    }

    /**
     * Refund `$units` of one line (the first by default) through the real action.
     *
     * @param  array<string, int>  $stockReturns
     */
    public static function refund(Order $order, int $units, int $lineIndex = 0, array $stockReturns = []): Order
    {
        return app(RecordRefund::class)($order->fresh(), [self::line($order, $lineIndex)->id => $units], null, $stockReturns);
    }

    /**
     * Cancel through the real action.
     */
    public static function cancel(Order $order, bool $adjustStock = false): Order
    {
        return app(CancelOrder::class)($order->fresh(), $adjustStock);
    }

    /**
     * The order's correctives, oldest first.
     *
     * @return Collection<int, Invoice>
     */
    public static function correctives(Order $order): Collection
    {
        return Invoice::query()->where('order_id', $order->getKey())->where('type', InvoiceType::Corrective)
            ->with('lines')->orderBy('sequence_number')->get();
    }

    /**
     * Money figures of an order, re-read: billable, collected, debt and uninvoiced.
     *
     * @return array{billable: string, collected: string, debt: string, uninvoiced: string, refunded: string}
     */
    public static function figures(Order $order): array
    {
        $fresh = $order->fresh();
        $balance = app(ComputeOrderInvoiceBalance::class)($fresh);

        return [
            'billable' => $fresh->billableAmount(),
            'collected' => (string) $fresh->collected_amount,
            'debt' => $fresh->debt(),
            'uninvoiced' => $balance['uninvoiced'],
            'refunded' => (string) $fresh->refunded_amount,
        ];
    }

    /**
     * Every statement a callback runs, lower-cased, in order (see `Shortcut::statements`).
     *
     * @param  Closure(): mixed  $callback
     * @return list<string>
     */
    public static function statements(Closure $callback): array
    {
        return Shortcut::statements($callback);
    }

    /**
     * Whether a statement is a locking read (`FOR UPDATE` / `FOR SHARE`) of the given table.
     */
    public static function locks(string $statement, string $table): bool
    {
        return str_contains($statement, "from `{$table}`") && (str_contains($statement, 'for update') || str_contains($statement, 'for share'));
    }

    /**
     * Index of the first statement matching a predicate, or null.
     *
     * @param  list<string>  $statements
     * @param  Closure(string): bool  $predicate
     */
    public static function firstIndex(array $statements, Closure $predicate): ?int
    {
        foreach ($statements as $index => $statement) {
            if ($predicate($statement)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Signed-component sums of the order's invoices (standard plus correctives), for chain assertions.
     *
     * @return array{base: string, tax: string, shipping: string, total: string}
     */
    public static function chainSums(Invoice $invoice): array
    {
        $chain = Invoice::query()->where('id', $invoice->id)->orWhere('corrects_invoice_id', $invoice->id)->get();

        return [
            'base' => Invoicing::sum($chain, 'subtotal'),
            'tax' => Invoicing::sum($chain, 'tax_amount'),
            'shipping' => Invoicing::sum($chain, 'shipping_amount'),
            'total' => Invoicing::sum($chain, 'total'),
        ];
    }

    /**
     * Everything a refused refund or cancellation must leave untouched: orders, lines, stock, refunds,
     * invoices and the numbering counters.
     *
     * @return array<string, mixed>
     */
    public static function world(): array
    {
        return [
            'orders' => DB::table('orders')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'items' => DB::table('order_items')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'stock' => Product::query()->orderBy('id')->pluck('stock', 'id')->all(),
            'refunds' => Refund::query()->count(),
            'invoices' => DB::table('invoices')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'invoice_lines' => DB::table('invoice_lines')->count(),
            'counters' => Numbering::snapshot(),
        ];
    }

    /**
     * The U-12 order: two lines (600.00 and 400.00), invoice 600.00 collected and invoice 400.00 uncollected, then the
     * 600.00 line fully refunded. Collected 0.00, payment status `PartiallyRefunded`, one uncollected live invoice.
     *
     * @return array{0: Order, 1: Invoice, 2: Invoice}
     */
    public static function partiallyRefundedNothingCollected(): array
    {
        $order = self::order([['Mug', 'MUG-1', 6, '100.00'], ['Plate', 'PLT-1', 4, '100.00']]);
        $collected = self::invoice($order, '600.00', true);
        $open = self::invoice($order, '400.00');
        self::refund($order, 6);

        return [$order->fresh(), $collected->fresh(), $open->fresh()];
    }
}
