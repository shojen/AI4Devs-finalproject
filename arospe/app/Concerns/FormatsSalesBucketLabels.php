<?php

namespace App\Concerns;

use App\Enums\SalesGranularity;
use Carbon\CarbonImmutable;

/**
 * The x label of a time bucket, shared by the dashboard's sales overview and the customer report
 * (story 0112) so both screens print identical labels.
 */
trait FormatsSalesBucketLabels
{
    /**
     * Formatted for the active locale (Day `D MMM`, Month `MMM YYYY`, Year `YYYY`), so the charts and
     * their tables show the same plain text.
     */
    protected function bucketLabel(CarbonImmutable $bucketStart, SalesGranularity $granularity): string
    {
        $label = $bucketStart->settings(['locale' => app()->getLocale()])->isoFormat(match ($granularity) {
            SalesGranularity::Day => 'D MMM',
            SalesGranularity::Month => 'MMM YYYY',
            SalesGranularity::Year => 'YYYY',
        });

        // CLDR abbreviates Spanish months with a full stop ("may.", "jul."); the labels read "1 may".
        return str_replace('.', '', $label);
    }
}
