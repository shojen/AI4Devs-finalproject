<?php

namespace App\Livewire\Customers;

use App\Actions\Customers\GetCustomerReportSeries;
use App\Concerns\ChecksAbilitiesSafely;
use App\Concerns\FormatsSalesBucketLabels;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The chart of the customer report (story 0112) and its text twin, drawn by
 * resources/js/customer-report-chart.js.
 *
 * Report validates the period and mounts a NEW instance (by key) for each one, so every property is
 * locked and nothing is updated in place. An actor who may not read the report gets an empty card
 * with no query and no refusal log; the check is in render() because a replayed snapshot skips mount().
 */
#[Lazy]
class ReportChart extends Component
{
    use ChecksAbilitiesSafely;
    use FormatsSalesBucketLabels;

    #[Locked]
    public string $customerId;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    #[Locked]
    public string $granularity = 'day';

    /** Whether the period has any order: a period of fully refunded orders is all zeros, not empty. */
    #[Locked]
    public bool $hasOrders = true;

    public function mount(string $customerId, string $from = '', string $to = '', string $granularity = 'day', bool $hasOrders = true): void
    {
        $this->customerId = $customerId;
        $this->from = $from;
        $this->to = $to;
        $this->granularity = $granularity;
        $this->hasOrders = $hasOrders;
    }

    public function placeholder(): string
    {
        return <<<'HTML'
        <div class="rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm dark:border-neutral-700 dark:bg-neutral-900" role="status">
            <span class="sr-only">{{ __('customers.report.chart.loading') }}</span>
            <flux:skeleton.group animate="shimmer" class="flex flex-col gap-4">
                <flux:skeleton class="h-6 w-48" />
                <flux:skeleton class="h-72 w-full" />
            </flux:skeleton.group>
        </div>
        HTML;
    }

    public function render(): View
    {
        // The policy ignores its target, so an unsaved customer is enough and nothing is queried.
        if (! $this->allowsSafely('viewReport', new Customer)) {
            return view('livewire.customers.report-chart', ['isAllowed' => false]);
        }

        $granularity = SalesGranularity::from($this->granularity);

        $series = app(GetCustomerReportSeries::class)(
            Customer::query()->findOrFail($this->customerId),
            $granularity,
            $this->day($this->from),
            $this->day($this->to),
        );

        $rows = array_map(fn (array $point): array => [
            'bucket' => $point['bucket'],
            'label' => $this->bucketLabel($point['label'], $granularity),
            'spent' => $point['spent'],
            'collected' => $point['collected'],
            'debt' => $point['debt'],
        ], $series['points']);

        return view('livewire.customers.report-chart', [
            'isAllowed' => true,
            'rows' => $rows,
            // Floats for plotting only; the table prints the decimal strings.
            'payload' => [
                'locale' => app()->getLocale(),
                'granularity' => $granularity->value,
                'labels' => array_column($rows, 'label'),
                'spent' => array_map(floatval(...), array_column($rows, 'spent')),
                'collected' => array_map(floatval(...), array_column($rows, 'collected')),
                'debt' => array_map(floatval(...), array_column($rows, 'debt')),
            ],
        ]);
    }

    protected function day(string $value): ?CarbonImmutable
    {
        return $value === '' ? null : CarbonImmutable::parse($value, config('app.timezone'));
    }
}
