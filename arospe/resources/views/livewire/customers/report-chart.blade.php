<?php
/**
 * View for App\Livewire\Customers\ReportChart (story 0112). The canvas wrapper is wire:ignore and is
 * hidden with x-show for a period without orders, never with an @if. The figures are also a real
 * table outside it. The payload travels in a hidden child so `x-data` stays constant.
 */
?>
<div>
    @if ($isAllowed)
        <section class="flex min-w-0 flex-col gap-4 rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm dark:border-neutral-700 dark:bg-neutral-900" x-data="customerReportChart">
            <div hidden x-ref="config" data-config="{{ json_encode([
                'payload' => $payload,
                'isEmpty' => ! $hasOrders,
                'strings' => [
                    'spent' => __('customers.report.chart.series.spent'),
                    'collected' => __('customers.report.chart.series.collected'),
                    'debt' => __('customers.report.chart.series.debt'),
                ],
            ], JSON_THROW_ON_ERROR) }}"></div>

            <h3 class="text-base font-semibold">{{ __('customers.report.chart.title') }}</h3>

            <div wire:ignore x-show="! isEmpty" class="relative h-72 w-full">
                <canvas x-ref="canvas" aria-hidden="true" data-test="report-chart-canvas"></canvas>
            </div>

            @if (! $hasOrders)
                <p class="flex h-72 items-center justify-center rounded-xl border border-dashed border-neutral-300 px-4 text-center text-sm text-neutral-500 dark:border-neutral-600 dark:text-neutral-400" data-test="report-chart-empty">{{ __('customers.report.chart.empty') }}</p>
            @endif

            <details class="text-sm" x-ref="data" x-on:toggle="rememberData()" data-test="report-chart-data">
                <summary class="w-fit cursor-pointer font-medium">{{ __('customers.report.chart.data_toggle') }}</summary>

                <div class="mt-3 max-h-96 overflow-auto">
                    <table class="w-full text-start">
                        <caption class="sr-only">{{ __('customers.report.chart.table_caption') }}</caption>
                        <thead>
                            <tr class="border-b border-neutral-200 dark:border-neutral-700">
                                <th scope="col" class="py-2 pe-4 text-start font-medium">{{ __('customers.report.chart.period') }}</th>
                                @foreach (['spent', 'collected', 'debt'] as $figure)
                                    <th scope="col" class="py-2 pe-4 text-end font-medium">{{ __('customers.report.chart.series.'.$figure) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr class="border-b border-neutral-100 dark:border-neutral-800" data-test="report-chart-row-{{ $row['bucket'] }}">
                                    <th scope="row" class="whitespace-nowrap py-2 pe-4 text-start font-normal">{{ $row['label'] }}</th>
                                    @foreach (['spent', 'collected', 'debt'] as $figure)
                                        <td class="whitespace-nowrap py-2 pe-4 text-end"><x-money :amount="$row[$figure]" class="font-mono" /></td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </section>
    @endif
</div>
