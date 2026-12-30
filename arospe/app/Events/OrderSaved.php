<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Raised by the Order model each time a row is created or changed (story 0112), once the outermost
 * transaction commits; a rolled-back order raises nothing.
 *
 * Carries the customer's identifier only, never the order: by the time a listener runs, the instance
 * may be stale. A query-builder write does not raise it.
 */
class OrderSaved implements ShouldDispatchAfterCommit
{
    public readonly string $customerId;

    public function __construct(Order $order)
    {
        $this->customerId = $order->customer_id;
    }
}
