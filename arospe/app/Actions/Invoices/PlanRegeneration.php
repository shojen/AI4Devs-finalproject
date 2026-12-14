<?php

namespace App\Actions\Invoices;

use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;

/**
 * The pure arithmetic of a regeneration (story 0108, FD-5), shared by RegenerateOrderInvoices and PreviewRegeneration so
 * the preview dialog can never show other numbers than the action performs. It reads the order's invoices and the issuer
 * settings without locking, writes nothing and authorizes nothing: the caller decides how the order was read.
 *
 * `collected` is C (the net collected), `billable` is B; the new invoices are one of C born collected and one of B - C
 * uncollected. `blockedReasonKey` is the translation key of the first reason the regeneration must be refused, or null.
 */
class PlanRegeneration
{
    public function __construct(
        private readonly ComputeOrderInvoiceBalance $computeOrderInvoiceBalance,
        private readonly ComputeInvoiceRemainder $computeInvoiceRemainder,
    ) {}

    /**
     * @return array{liveInvoiceCount: int, voidedTotal: numeric-string, collected: numeric-string, billable: numeric-string, newCollectedAmount: numeric-string, newUncollectedAmount: numeric-string, requiresCollect: bool, blockedReasonKey: ?string}
     */
    public function __invoke(Order $order): array
    {
        $invoices = Invoice::query()->where('order_id', $order->getKey())->get();
        $live = $invoices->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->voided_at === null);

        $liveInvoiceCount = 0;
        $voidedTotal = '0.00';

        foreach ($live as $invoice) {
            $remainder = ($this->computeInvoiceRemainder)($invoice, $invoices);

            if (bccomp($remainder['total'], '0.00', 2) > 0) {
                $liveInvoiceCount++;
                $voidedTotal = bcadd($voidedTotal, $remainder['total'], 2);
            }
        }

        $balance = ($this->computeOrderInvoiceBalance)($order);
        $collected = $balance['netCollected'];
        $billable = $balance['billable'];
        $uncollected = bcsub($billable, $collected, 2);

        return [
            'liveInvoiceCount' => $liveInvoiceCount,
            'voidedTotal' => $voidedTotal,
            'collected' => $collected,
            'billable' => $billable,
            'newCollectedAmount' => $collected,
            'newUncollectedAmount' => bccomp($uncollected, '0.00', 2) > 0 ? $uncollected : '0.00',
            'requiresCollect' => bccomp($collected, '0.00', 2) > 0,
            'blockedReasonKey' => $this->blockedReasonKey($order, $live->isEmpty(), $collected, $billable),
        ];
    }

    /**
     * @param  numeric-string  $collected
     * @param  numeric-string  $billable
     */
    private function blockedReasonKey(Order $order, bool $hasNoLiveInvoice, string $collected, string $billable): ?string
    {
        if (! $order->isInvoiceOutOfDate() || $order->status === OrderStatus::Cancelled || $hasNoLiveInvoice) {
            return 'invoices.errors.not_out_of_date';
        }

        if (bccomp($collected, $billable, 2) > 0) {
            return 'invoices.errors.collected_exceeds_billable';
        }

        $settings = InvoiceSetting::query()->find(InvoiceSetting::SINGLETON_ID) ?? InvoiceSetting::defaults();

        if (blank($settings->issuer_legal_name) || blank($settings->issuer_tax_id) || blank($settings->issuer_address_line1)) {
            return 'invoices.errors.issuer_incomplete';
        }

        return null;
    }
}
