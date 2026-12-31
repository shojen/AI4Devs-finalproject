<?php

namespace App\Actions\Customers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * An opaque mark that changes whenever a customer's orders do (story 0112), so an open report can ask
 * "did anything change?" without reading the orders.
 *
 * A customer with no mark (none saved yet, or a cleared cache) has the empty revision; losing a mark
 * costs one extra redraw. If writing a mark fails, an open report catches up on the next saved order or
 * the next change of period.
 */
class CustomerReportRevision
{
    public function current(string $customerId): string
    {
        $revision = Cache::get($this->key($customerId));

        return is_string($revision) ? $revision : '';
    }

    public function change(string $customerId): void
    {
        Cache::forever($this->key($customerId), (string) Str::ulid());
    }

    private function key(string $customerId): string
    {
        return 'customers.report-revision.'.$customerId;
    }
}
