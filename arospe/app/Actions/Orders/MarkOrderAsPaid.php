<?php

namespace App\Actions\Orders;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Actions\Invoices\ApplyInvoiceCollection;
use App\Actions\Invoices\ComputeOrderInvoiceBalance;
use App\Actions\Invoices\IssueInvoiceForOrder;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Story 0106a (reworking story 0084) -- "Mark as paid" as the invoice shortcut: it issues one invoice for
 * whatever is not yet invoiced and collects every live uncollected invoice of the order, in one transaction,
 * so the order's payment status is derived (`SyncOrderCollection`): `Paid`, or the refund state for a pending
 * order that already has refunds recorded. It never writes `payment_status` itself, never writes
 * `order_payments` and never sends mail.
 *
 * Order of work:
 *
 * 1. Authorize `markPaid` (`orders.edit` and `invoices.collect`) through the refusal-logging wrapper.
 * 2. Load the invoice-total aggregate on the caller's order and run the advisory state guards on it (outside
 *    the transaction): cancelled, out of date, stored refund state, not awaiting payment or nothing owed. When
 *    an invoice has to be issued, authorize `create` on invoices, still before any lock.
 * 3. One transaction: lock the `orders` row first and re-run the guards on it; decide "must issue" with a
 *    plain balance read (safe under the order lock); when it must issue, re-authorize `create` if the pre-read
 *    did not need it and call `IssueInvoiceForOrder` (settings and sequence locks before its own locking read
 *    of the invoices, the documented lock order); only then the locking read of the live uncollected standard
 *    invoices and `ApplyInvoiceCollection` over them.
 *
 * The "must issue" decision reads the balance without locking on purpose: it is the transaction's first
 * consistent read and runs after the `orders` lock, which every invoice writer takes first, so its snapshot
 * cannot be older than the last committed invoice. A locking read there would take invoice locks before the
 * sequence lock and invert the documented lock order. Do not add a read of `invoices` before it, and do not
 * call this action inside an outer transaction that already read them. When, under the lock, nothing is
 * uninvoiced and no live uncollected invoice exists, the action refuses with `already_paid` so a success
 * message always means a collection happened.
 *
 * A `ValidationException` thrown by a collaborator, under any key, is rethrown inside the transaction on
 * `payment_status` with its first message unchanged, so everything rolls back and the callers need no change.
 * State refusals bind every actor (a Super Admin too) and are not logged; permission refusals are.
 */
class MarkOrderAsPaid
{
    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
        private readonly IssueInvoiceForOrder $issueInvoiceForOrder,
        private readonly ApplyInvoiceCollection $applyInvoiceCollection,
        private readonly ComputeOrderInvoiceBalance $computeOrderInvoiceBalance,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(Order $order, PaymentMethod $paymentMethod, OrderPaymentType $type): Order
    {
        $this->logRefusedPrivilegedAttempt->authorize('markPaid', $order, targetType: 'order', targetId: $order->id);

        $actor = Auth::user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $order->loadSum('invoices', 'total');

        $this->assertMarkable($order);

        $authorizedToIssue = $order->needsInvoiceToMarkAsPaid();

        if ($authorizedToIssue) {
            $this->authorizeIssuing();
        }

        DB::transaction(function () use ($order, $paymentMethod, $type, $actor, $authorizedToIssue): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if (! $locked instanceof Order) {
                throw new LogicException('The order row could not be locked.');
            }

            $this->assertMarkable($locked);

            try {
                if (bccomp(($this->computeOrderInvoiceBalance)($locked)['uninvoiced'], '0.00', 2) > 0) {
                    if (! $authorizedToIssue) {
                        $this->authorizeIssuing();
                    }

                    ($this->issueInvoiceForOrder)($locked, null, $actor);
                }

                $invoices = array_values(Invoice::query()
                    ->where('order_id', $locked->getKey())
                    ->where('type', InvoiceType::Standard->value)
                    ->whereNull('voided_at')
                    ->whereNull('collected_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->all());

                if ($invoices === []) {
                    throw ValidationException::withMessages(['payment_status' => __('orders.payment.already_paid')]);
                }

                ($this->applyInvoiceCollection)($locked, $invoices, $paymentMethod, $type, $actor);
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->first();

                throw ValidationException::withMessages(['payment_status' => [is_string($message) ? $message : __('orders.payment.already_paid')]]);
            }
        });

        return $order->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeIssuing(): void
    {
        $this->logRefusedPrivilegedAttempt->authorize('create', Invoice::class, targetType: 'invoice');
    }

    /**
     * The state guards, first match wins; they bind every actor and are not logged.
     *
     * @throws ValidationException
     */
    private function assertMarkable(Order $order): void
    {
        $key = match (true) {
            $order->status === OrderStatus::Cancelled => 'cancelled_blocked',
            $order->isInvoiceOutOfDate() => 'out_of_date',
            in_array($order->payment_status, [PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true) => 'refunded_blocked',
            ! $order->canMarkAsPaid() => 'already_paid',
            default => null,
        };

        if ($key !== null) {
            throw ValidationException::withMessages(['payment_status' => __('orders.payment.'.$key)]);
        }
    }
}
