<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\ToNumericString;
use App\Models\Invoice;

/**
 * What is left of one standard invoice after the correctives that name it (story 0107): its base, tax,
 * shipping and total plus the signed amounts of those correctives, as scale-2 strings. Pure over the
 * rows it is given, so the caller decides how they were read (under lock).
 */
class ComputeInvoiceRemainder
{
    public function __construct(private readonly ToNumericString $toNumericString) {}

    /**
     * @param  iterable<Invoice>  $correctives  Only the correctives of `$invoice` are summed; others are ignored.
     * @return array{base: numeric-string, tax: numeric-string, shipping: numeric-string, total: numeric-string}
     */
    public function __invoke(Invoice $invoice, iterable $correctives): array
    {
        $toNumeric = $this->toNumericString;
        $remainder = [
            'base' => $toNumeric((string) $invoice->subtotal),
            'tax' => $toNumeric((string) $invoice->tax_amount),
            'shipping' => $toNumeric((string) $invoice->shipping_amount),
            'total' => $toNumeric((string) $invoice->total),
        ];

        foreach ($correctives as $corrective) {
            if ($corrective->corrects_invoice_id !== $invoice->getKey()) {
                continue;
            }

            $remainder['base'] = bcadd($remainder['base'], $toNumeric((string) $corrective->subtotal), 2);
            $remainder['tax'] = bcadd($remainder['tax'], $toNumeric((string) $corrective->tax_amount), 2);
            $remainder['shipping'] = bcadd($remainder['shipping'], $toNumeric((string) $corrective->shipping_amount), 2);
            $remainder['total'] = bcadd($remainder['total'], $toNumeric((string) $corrective->total), 2);
        }

        return $remainder;
    }
}
