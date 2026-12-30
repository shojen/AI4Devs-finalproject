<?php

namespace App\Listeners;

use App\Actions\Customers\CustomerReportRevision;
use App\Events\OrderSaved;

/**
 * Tells the open reports of a customer that their figures changed (story 0112).
 *
 * The order is already committed and other after-commit work follows (the automatic invoice, the
 * notifications), so a failing cache is reported and never thrown.
 */
class MarkCustomerReportChanged
{
    public function __construct(
        private readonly CustomerReportRevision $revision,
    ) {}

    public function handle(OrderSaved $event): void
    {
        rescue(fn () => $this->revision->change($event->customerId));
    }
}
