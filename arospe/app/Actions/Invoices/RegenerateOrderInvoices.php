<?php

namespace App\Actions\Invoices;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Regenerates the invoices of an out-of-date order (story 0108, U-4, U-10, FD-6..FD-9): every live standard invoice is
 * voided by a corrective (reason `order_edited`) and new invoices are issued for the real billable amount, keeping what
 * was collected as one collected, carried-over invoice. Only the order id reaches the action; everything else is read
 * under lock.
 *
 * In this order: `invoices.create` is authorized first (and `invoices.collect` too when a collected amount exists, from a
 * plain pre-read; rechecked inside), both through the refusal-logging wrapper against the order, before any state is read.
 * Then one transaction: the `orders` row FOR UPDATE, the shared PlanRegeneration (refusing when the order is not out of
 * date, when the collected amount exceeds the billable, or when the issuer data is incomplete), the settings FOR SHARE and
 * both sequence rows FOR UPDATE in one call, the locking read of the order's invoices inside VoidLiveInvoices, the mark
 * cleared (CreateStandardInvoice refuses while it is set), the carried-over invoice of C born collected, the invoice of
 * B - C uncollected and the collection synchronised. Every number is consumed in that one transaction, so any failure
 * returns all of them and keeps the mark.
 */
class RegenerateOrderInvoices
{
    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
        private readonly PlanRegeneration $planRegeneration,
        private readonly AllocateInvoiceNumber $allocateInvoiceNumber,
        private readonly VoidLiveInvoices $voidLiveInvoices,
        private readonly CreateStandardInvoice $createStandardInvoice,
        private readonly SyncOrderCollection $syncOrderCollection,
        private readonly IsInvoiceNumberCollision $isInvoiceNumberCollision,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(Order $order): Order
    {
        $this->logRefusedPrivilegedAttempt->authorize('create', Invoice::class, targetType: 'order', targetId: $order->getKey());

        $storedCollected = Order::query()->whereKey($order->getKey())->value('collected_amount');

        if (is_numeric($storedCollected) && bccomp((string) $storedCollected, '0', 2) > 0) {
            $this->authorizeCollect($order);
        }

        $actor = Auth::user();
        $actor = $actor instanceof User ? $actor : null;

        try {
            $regenerated = DB::transaction(function () use ($order, $actor): Order {
                $lockedOrder = Order::query()->whereKey($order->getKey())->lockForUpdate()->first()
                    ?? throw (new ModelNotFoundException)->setModel(Order::class, [$order->getKey()]);

                $plan = ($this->planRegeneration)($lockedOrder);

                if ($plan['blockedReasonKey'] !== null) {
                    throw ValidationException::withMessages(['invoice' => [__($plan['blockedReasonKey'])]]);
                }

                if ($plan['requiresCollect']) {
                    $this->authorizeCollect($lockedOrder);
                }

                $at = now();
                $this->allocateInvoiceNumber->lock([InvoiceType::Corrective, InvoiceType::Standard], $at);

                $correctives = ($this->voidLiveInvoices)($lockedOrder, InvoiceCorrectionReason::OrderEdited, false, $actor, $at);

                $carriedOver = $plan['requiresCollect'] ? $this->carriedOverCollection($correctives, $actor) : null;

                $lockedOrder->forceFill(['invoice_out_of_date_at' => null])->save();

                if ($carriedOver !== null) {
                    ($this->createStandardInvoice)($lockedOrder, $plan['newCollectedAmount'], $actor, $carriedOver);
                }

                if (bccomp($plan['newUncollectedAmount'], '0.00', 2) > 0) {
                    ($this->createStandardInvoice)($lockedOrder, $plan['newUncollectedAmount'], $actor);
                }

                ($this->syncOrderCollection)($lockedOrder);

                return $lockedOrder->refresh();
            });
        } catch (QueryException $exception) {
            if (($this->isInvoiceNumberCollision)($exception)) {
                throw ValidationException::withMessages(['invoice' => [__('invoices.errors.number_collision')]]);
            }

            throw $exception;
        }

        Log::info('Invoices regenerated', ['actor_id' => $actor?->getKey(), 'order_id' => $regenerated->getKey()]);

        return $regenerated;
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeCollect(Order $order): void
    {
        $this->logRefusedPrivilegedAttempt->authorize('collect', app(Invoice::class), targetType: 'order', targetId: $order->getKey());
    }

    /**
     * The collection record of the carried-over invoice (FD-8): the date, method and type of the collected corrected invoice
     * with the latest collection (a tie goes to the highest invoice number), collected by the regenerating user.
     *
     * @param  list<Invoice>  $correctives
     * @return array{collected_at: mixed, collected_by: string|null, collection_payment_method_id: string|null, collection_type: mixed, collection_carried_over: bool}
     */
    private function carriedOverCollection(array $correctives, ?User $actor): array
    {
        $ids = array_map(fn (Invoice $corrective): ?string => $corrective->corrects_invoice_id, $correctives);

        $source = Invoice::query()
            ->whereIn('id', array_filter($ids))
            ->whereNotNull('collected_at')
            ->get()
            ->sort(fn (Invoice $a, Invoice $b): int => [$b->collected_at, $b->sequence_year, $b->sequence_number] <=> [$a->collected_at, $a->sequence_year, $a->sequence_number])
            ->first();

        return [
            'collected_at' => $source->collected_at ?? now(),
            'collected_by' => $actor?->getKey(),
            'collection_payment_method_id' => $source?->collection_payment_method_id,
            'collection_type' => $source?->collection_type,
            'collection_carried_over' => true,
        ];
    }
}
