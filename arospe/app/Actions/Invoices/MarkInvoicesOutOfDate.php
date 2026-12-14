<?php

namespace App\Actions\Invoices;

use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Marks an order's invoices "out of date" after an edit (story 0108, FD-1). It sets `invoice_out_of_date_at` to the
 * current moment only when it is still null and the order is not cancelled and has a live standard invoice; it never
 * clears the mark (only regeneration and cancellation do) and never moves an earlier timestamp. Authorizes nothing:
 * a collaborator called by the shared totals hook, inside the transaction that locked the order.
 */
class MarkInvoicesOutOfDate
{
    /**
     * @throws LogicException
     */
    public function __invoke(Order $lockedOrder): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The out-of-date mark must be set inside the transaction that locked the order.');
        }

        if ($lockedOrder->invoice_out_of_date_at !== null || $lockedOrder->status === OrderStatus::Cancelled) {
            return;
        }

        $hasLiveInvoice = Invoice::query()
            ->where('order_id', $lockedOrder->getKey())
            ->where('type', InvoiceType::Standard)
            ->whereNull('voided_at')
            ->exists();

        if (! $hasLiveInvoice) {
            return;
        }

        $lockedOrder->forceFill(['invoice_out_of_date_at' => now()])->save();
    }
}
