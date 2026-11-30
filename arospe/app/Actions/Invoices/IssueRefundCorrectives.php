<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\ToNumericString;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceLineKind;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Settles the refund rows just recorded against the order's collected live standard invoices (story 0107,
 * FD-1, FD-5, FD-6): one tax-exclusive corrective per corrected invoice, newest invoice first, spilling to
 * older ones. Opens no transaction: the caller has locked the order and the corrective sequence in the same
 * closure; the locking read of the order's invoices is taken here, after the sequence lock.
 *
 * When one corrective takes the whole refund and the corrected invoice is itemised, its lines are the refunded
 * items (negative quantity, positive unit price, the refund id); otherwise there is one concept line per
 * refund-row slice.
 */
class IssueRefundCorrectives
{
    public function __construct(
        private readonly AllocateRefundToInvoices $allocateRefundToInvoices,
        private readonly ComputeInvoiceRemainder $computeInvoiceRemainder,
        private readonly CreateCorrectiveInvoice $createCorrectiveInvoice,
        private readonly ResolveInvoiceLocale $resolveInvoiceLocale,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @param  list<Refund>  $refunds  The refund rows written in this transaction.
     * @return list<Invoice> The correctives, in issue order.
     *
     * @throws LogicException
     */
    public function __invoke(Order $lockedOrder, array $refunds, ?User $actor, ?CarbonInterface $at = null): array
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Refund correctives must be issued inside the transaction that locked the order.');
        }

        $invoices = Invoice::query()->where('order_id', $lockedOrder->getKey())->orderBy('id')->lockForUpdate()->get();
        $toNumeric = $this->toNumericString;

        $candidates = $invoices
            ->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->isCollected() && $invoice->voided_at === null)
            ->sort(fn (Invoice $a, Invoice $b): int => [$b->issued_at, $b->id] <=> [$a->issued_at, $a->id])
            ->values();

        $byId = $candidates->keyBy('id');
        $input = [];

        foreach ($candidates as $invoice) {
            $input[] = ['invoice_id' => $invoice->id, 'remaining_base' => ($this->computeInvoiceRemainder)($invoice, $invoices)['base']];
        }

        $rows = array_map(fn (Refund $refund): array => ['refund_id' => $refund->id, 'amount' => $toNumeric((string) $refund->amount)], $refunds);
        $slices = ($this->allocateRefundToInvoices)($input, $rows);

        $perInvoice = [];

        foreach ($slices as $slice) {
            $perInvoice[$slice['invoice_id']][] = $slice;
        }

        $refundsById = [];

        foreach ($refunds as $refund) {
            $refundsById[$refund->id] = $refund;
        }

        $issued = [];

        foreach ($perInvoice as $invoiceId => $invoiceSlices) {
            $corrected = $byId->get($invoiceId) ?? throw new LogicException('The corrected invoice is not a candidate.');
            $amount = '0.00';

            foreach ($invoiceSlices as $slice) {
                $amount = bcadd($amount, $slice['amount'], 2);
            }

            $lines = $this->lines($corrected, $invoiceSlices, $refundsById, count($perInvoice) === 1);
            $issued[] = ($this->createCorrectiveInvoice)($corrected, $amount, InvoiceCorrectionReason::Refund, $actor, $lines, $at);
        }

        return $issued;
    }

    /**
     * @param  list<array{invoice_id: string, refund_id: string, amount: numeric-string}>  $slices
     * @param  array<string, Refund>  $refundsById
     * @return list<array<string, mixed>>
     */
    private function lines(Invoice $corrected, array $slices, array $refundsById, bool $singleInvoice): array
    {
        $toNumeric = $this->toNumericString;
        $wholeRefunds = $singleInvoice && count($slices) === count($refundsById);

        foreach ($slices as $slice) {
            if (bccomp($slice['amount'], $toNumeric((string) $refundsById[$slice['refund_id']]->amount), 2) !== 0) {
                $wholeRefunds = false;
            }
        }

        $itemised = $corrected->lines()->count() > 0 && $corrected->lines()->where('kind', '!=', InvoiceLineKind::Item->value)->doesntExist();

        $lines = [];

        if ($wholeRefunds && $itemised) {
            foreach ($slices as $position => $slice) {
                $refund = $refundsById[$slice['refund_id']];
                $item = $refund->orderItem;

                $lines[] = [
                    'order_item_id' => $item->getKey(),
                    'refund_id' => $refund->id,
                    'position' => $position + 1,
                    'kind' => InvoiceLineKind::Item,
                    'description' => $item->product_name,
                    'sku' => $item->product_sku,
                    'quantity' => -$refund->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'tax_rate' => null,
                    'line_subtotal' => bcmul($slice['amount'], '-1', 2),
                    'tax_amount' => '0.00',
                    'line_total' => bcmul($slice['amount'], '-1', 2),
                ];
            }

            return $lines;
        }

        $description = __('invoices.lines.refund_on_order', ['number' => $corrected->order_number], ($this->resolveInvoiceLocale)());

        foreach ($slices as $position => $slice) {
            $lines[] = [
                'order_item_id' => null,
                'refund_id' => $slice['refund_id'],
                'position' => $position + 1,
                'kind' => InvoiceLineKind::Adjustment,
                'description' => $description,
                'sku' => null,
                'quantity' => -1,
                'unit_price' => $slice['amount'],
                'tax_rate' => null,
                'line_subtotal' => bcmul($slice['amount'], '-1', 2),
                'tax_amount' => '0.00',
                'line_total' => bcmul($slice['amount'], '-1', 2),
            ];
        }

        return $lines;
    }
}
