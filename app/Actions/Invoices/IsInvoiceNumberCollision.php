<?php

namespace App\Actions\Invoices;

use Illuminate\Database\QueryException;

/**
 * Is this database error a duplicate on `invoices.number` (story 0101b FD-2, reused by story 0107)?
 * Callers translate it themselves, after their transaction has rolled back.
 */
class IsInvoiceNumberCollision
{
    public function __invoke(QueryException $exception): bool
    {
        return self::matches($exception);
    }

    /**
     * Static form for callers whose constructor must stay unchanged.
     */
    public static function matches(QueryException $exception): bool
    {
        return ($exception->errorInfo[1] ?? null) === 1062
            && str_contains($exception->getMessage(), 'invoices_number_unique');
    }
}
