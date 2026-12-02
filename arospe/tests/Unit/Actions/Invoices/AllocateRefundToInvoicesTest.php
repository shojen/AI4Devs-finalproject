<?php

// Story 0107 (T-3, FD-6, C-3) -- the pure allocation of refund rows over the collected invoices, newest first.
// Invoices are 300 / 300 / 400 (newest first: N, M, O); `remaining_base` is what each can still be corrected by.

use App\Actions\Invoices\AllocateRefundToInvoices;

/**
 * @param  list<array{invoice_id: string, refund_id: string, amount: string}>  $slices
 */
function sliceTotal(array $slices, string $key, string $value): string
{
    $sum = '0.00';

    foreach ($slices as $slice) {
        if ($slice[$key] === $value) {
            $sum = bcadd($sum, $slice['amount'], 2);
        }
    }

    return $sum;
}

dataset('refund_allocations', [
    'one slice, newest invoice' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '100.00']]],
    'exactly the newest invoice' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '300.00']]],
    'one row spilling over two invoices' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '350.00']]],
    'two rows spilling over three invoices' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '250.00'], ['r2', '450.00']]],
    'a refund of 700' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '700.00']]],
    'every remaining base' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '1000.00']]],
    'one cent' => [[['N', '300.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '0.01']]],
    'prior correctives shrank the newest invoice' => [[['N', '120.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '350.00']]],
    'taxed or shipped invoices (remaining base below remaining total)' => [[['N', '248.00'], ['M', '248.00'], ['O', '331.00']], [['r1', '500.00'], ['r2', '0.01']]],
    'an exhausted newest invoice is skipped, not given a 0.00 slice' => [[['N', '0.00'], ['M', '300.00'], ['O', '400.00']], [['r1', '100.00']]],
]);

test('every refund row is allocated exactly, no invoice goes beyond its remaining base and no slice is 0.00 or negative (T-3, C-3)', function (array $invoices, array $rows) {
    $input = array_map(fn (array $row): array => ['invoice_id' => $row[0], 'remaining_base' => $row[1]], $invoices);
    $refunds = array_map(fn (array $row): array => ['refund_id' => $row[0], 'amount' => $row[1]], $rows);

    $slices = app(AllocateRefundToInvoices::class)($input, $refunds);

    foreach ($rows as [$refundId, $amount]) {
        expect(sliceTotal($slices, 'refund_id', $refundId))->toBe($amount);
    }

    foreach ($invoices as [$invoiceId, $remaining]) {
        expect(bccomp(sliceTotal($slices, 'invoice_id', $invoiceId), $remaining, 2))->toBeLessThanOrEqual(0);
    }

    foreach ($slices as $slice) {
        expect(bccomp($slice['amount'], '0.00', 2))->toBe(1);
    }
})->with('refund_allocations');

test('the newest invoice is filled first and only then the next older one (T-3, FD-6)', function () {
    $slices = app(AllocateRefundToInvoices::class)(
        [['invoice_id' => 'N', 'remaining_base' => '300.00'], ['invoice_id' => 'M', 'remaining_base' => '300.00'], ['invoice_id' => 'O', 'remaining_base' => '400.00']],
        [['refund_id' => 'r1', 'amount' => '350.00']],
    );

    expect($slices)->toBe([
        ['invoice_id' => 'N', 'refund_id' => 'r1', 'amount' => '300.00'],
        ['invoice_id' => 'M', 'refund_id' => 'r1', 'amount' => '50.00'],
    ]);
});

test('two rows are allocated in order, the second continuing where the first stopped (T-3)', function () {
    $slices = app(AllocateRefundToInvoices::class)(
        [['invoice_id' => 'N', 'remaining_base' => '300.00'], ['invoice_id' => 'M', 'remaining_base' => '300.00']],
        [['refund_id' => 'r1', 'amount' => '250.00'], ['refund_id' => 'r2', 'amount' => '100.00']],
    );

    expect($slices)->toBe([
        ['invoice_id' => 'N', 'refund_id' => 'r1', 'amount' => '250.00'],
        ['invoice_id' => 'N', 'refund_id' => 'r2', 'amount' => '50.00'],
        ['invoice_id' => 'M', 'refund_id' => 'r2', 'amount' => '50.00'],
    ]);
});
