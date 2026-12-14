<?php

namespace App\Actions\Invoices;

use App\Models\Order;

/**
 * The shared hook every totals change of an order goes through (story 0106, FD-15). Called from
 * RecalculateOrderTotals and the two tax resolvers, inside the caller's transaction, on the locked order. It
 * synchronises the collection and, when the invoiced content changed (story 0108, FD-1), marks the order's invoices
 * out of date. Authorizes nothing: a collaborator of already-authorized actions.
 */
class AfterOrderTotalsChanged
{
    public function __construct(
        private readonly SyncOrderCollection $syncOrderCollection,
        private readonly MarkInvoicesOutOfDate $markInvoicesOutOfDate,
    ) {}

    /**
     * @param  bool  $invoicedContentChanged  Line edits always pass true; the resolvers only when tax or total changed.
     */
    public function __invoke(Order $lockedOrder, bool $invoicedContentChanged = true): void
    {
        ($this->syncOrderCollection)($lockedOrder);

        if ($invoicedContentChanged) {
            ($this->markInvoicesOutOfDate)($lockedOrder);
        }
    }
}
