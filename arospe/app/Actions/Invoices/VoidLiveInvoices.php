<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\ToNumericString;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Voids every live standard invoice of an order with one corrective each, taking the invoice's whole remaining
 * base, tax and shipping (story 0107, FD-1, FD-3, FD-10; reused unchanged by 0108). Opens no transaction: the
 * caller has locked the order and the corrective sequence in the same closure; the locking read of the order's
 * invoices is taken here, after the sequence lock. Invoices are processed in issue order.
 *
 * `$onlyUncollected` skips the collected ones (the full-refund voiding); without it, a collected live invoice is a
 * programming error (cancellation refuses before getting here) and throws, except for the `order_edited` reason
 * (story 0108), whose regeneration voids collected invoices too and carries the collected money over to a new invoice.
 */
class VoidLiveInvoices
{
    public function __construct(
        private readonly ComputeInvoiceRemainder $computeInvoiceRemainder,
        private readonly CreateCorrectiveInvoice $createCorrectiveInvoice,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @return list<Invoice> The correctives, in issue order.
     *
     * @throws LogicException
     */
    public function __invoke(Order $lockedOrder, InvoiceCorrectionReason $reason, bool $onlyUncollected, ?User $actor, ?CarbonInterface $at = null): array
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Live invoices must be voided inside the transaction that locked the order.');
        }

        $invoices = Invoice::query()->where('order_id', $lockedOrder->getKey())->orderBy('id')->lockForUpdate()->get();

        $live = $invoices
            ->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->voided_at === null)
            ->sort(fn (Invoice $a, Invoice $b): int => [$a->issued_at, $a->id] <=> [$b->issued_at, $b->id])
            ->values();

        $issued = [];

        foreach ($live as $invoice) {
            if ($invoice->isCollected()) {
                if ($onlyUncollected) {
                    continue;
                }

                if ($reason !== InvoiceCorrectionReason::OrderEdited) {
                    throw new LogicException('A collected invoice cannot be voided by a cancellation.');
                }
            }

            $remainder = ($this->computeInvoiceRemainder)($invoice, $invoices);

            if (bccomp($remainder['total'], '0.00', 2) <= 0) {
                continue;
            }

            $hasCorrectives = $invoices->contains(fn (Invoice $other): bool => $other->corrects_invoice_id === $invoice->getKey());
            $issued[] = ($this->createCorrectiveInvoice)(
                $invoice,
                $remainder['total'],
                $reason,
                $actor,
                $hasCorrectives ? null : $this->mirror($invoice),
                $at,
            );
        }

        return $issued;
    }

    /**
     * The invoice's lines, one for one, with negated quantity and amounts.
     *
     * @return list<array<string, mixed>>
     */
    private function mirror(Invoice $invoice): array
    {
        return array_values($invoice->lines()->orderBy('position')->get()->map(fn (InvoiceLine $line): array => [
            'order_item_id' => $line->order_item_id,
            'refund_id' => null,
            'position' => $line->position,
            'kind' => $line->kind,
            'description' => $line->description,
            'sku' => $line->sku,
            'quantity' => -$line->quantity,
            'unit_price' => $line->unit_price,
            'tax_rate' => $line->tax_rate,
            'line_subtotal' => $this->negate(($this->toNumericString)($line->line_subtotal)),
            'tax_amount' => $this->negate(($this->toNumericString)($line->tax_amount)),
            'line_total' => $this->negate(($this->toNumericString)($line->line_total)),
        ])->all());
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private function negate(string $value): string
    {
        return bccomp($value, '0.00', 2) === 0 ? '0.00' : bcmul($value, '-1', 2);
    }
}
