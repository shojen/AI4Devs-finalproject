<?php

namespace App\Actions\Invoices;

use LogicException;

/**
 * Spreads refund rows over the collected invoices, newest first (story 0107, FD-6). Pure: no database.
 *
 * Each invoice takes at most its remaining base, the rest spills to the next older one, rows are consumed in
 * order, no slice is 0.00 and the slices of a row add up to its amount exactly.
 */
class AllocateRefundToInvoices
{
    /**
     * @param  list<array{invoice_id: string, remaining_base: numeric-string}>  $collectedNewestFirst
     * @param  list<array{refund_id: string, amount: numeric-string}>  $rows
     * @return list<array{invoice_id: string, refund_id: string, amount: numeric-string}>
     *
     * @throws LogicException when the invoices cannot take the whole refund (the cap prevents it)
     */
    public function __invoke(array $collectedNewestFirst, array $rows): array
    {
        /** @var list<array{invoice_id: string, base: numeric-string}> $remaining */
        $remaining = [];

        foreach ($collectedNewestFirst as $candidate) {
            $remaining[] = ['invoice_id' => $candidate['invoice_id'], 'base' => $candidate['remaining_base']];
        }

        $slices = [];

        foreach ($rows as $row) {
            $left = $row['amount'];

            foreach ($remaining as $index => $candidate) {
                if (bccomp($left, '0.00', 2) <= 0) {
                    break;
                }

                if (bccomp($candidate['base'], '0.00', 2) <= 0) {
                    continue;
                }

                $take = bccomp($left, $candidate['base'], 2) < 0 ? $left : $candidate['base'];
                $slices[] = ['invoice_id' => $candidate['invoice_id'], 'refund_id' => $row['refund_id'], 'amount' => $take];
                $remaining[$index]['base'] = bcsub($candidate['base'], $take, 2);
                $left = bcsub($left, $take, 2);
            }

            if (bccomp($left, '0.00', 2) > 0) {
                throw new LogicException('The collected invoices cannot take the whole refund.');
            }
        }

        return $slices;
    }
}
