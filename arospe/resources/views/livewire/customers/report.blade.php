<?php
/**
 * View for App\Livewire\Customers\Report (story 0112). Prints the summary as it arrives: no
 * arithmetic here, money through <x-money>. The hook names are the contract in
 * tests/Support/Customers/CustomerReportUi.php.
 */
$cardClasses = 'rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm dark:border-neutral-700 dark:bg-neutral-900';
$tileDefinitions = ['orders' => 'orders', 'spent' => 'spent', 'average' => 'average', 'debt' => 'owes_now'];
$loadingTargets = 'applyPreset,applyRange,granularity';
$owesMoney = bccomp($summary['owedNow'], '0', 2) > 0;
?>
<div class="flex w-full min-w-0 flex-col gap-6" wire:poll.5s="refreshIfChanged">
    <x-slot:heading>{{ __('customers.report.heading', ['name' => $customer->name]) }}</x-slot:heading>

    <div>
        <flux:button variant="ghost" size="sm" icon="arrow-left" :href="route('customers.show', $customer)" wire:navigate data-test="report-back">
            {{ __('customers.report.back') }}
        </flux:button>
    </div>

    @if ($hasNeverOrdered)
        <div class="flex flex-col items-center gap-4 rounded-lg border border-zinc-200 p-8 text-center dark:border-zinc-700" data-test="report-no-orders">
            <flux:text>{{ __('customers.report.no_orders') }}</flux:text>
        </div>
    @else
        <div class="flex flex-col gap-3 {{ $cardClasses }}">
            <div class="flex items-center justify-between gap-3">
                <flux:text data-test="report-subtitle">{{ __('customers.report.subtitle', ['from' => $periodFrom, 'to' => $periodTo]) }}</flux:text>
                <span wire:loading wire:target="{{ $loadingTargets }}" class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('customers.report.updating') }}</span>
            </div>

            <div class="flex flex-wrap items-end gap-4" role="group" aria-label="{{ __('customers.report.filters_label') }}">
                <flux:radio.group wire:model.live="granularity" variant="segmented" size="sm" :label="__('customers.report.granularity.label')" data-test="report-granularity">
                    @foreach (['day', 'month', 'year'] as $option)
                        <flux:radio :value="$option" :label="__('customers.report.granularity.'.$option)" />
                    @endforeach
                </flux:radio.group>

                <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('customers.report.presets.label') }}">
                    @foreach ($presets as $preset)
                        <flux:button
                            size="sm"
                            wire:click="applyPreset('{{ $preset }}')"
                            :variant="$activePreset === $preset ? 'primary' : 'filled'"
                            aria-pressed="{{ $activePreset === $preset ? 'true' : 'false' }}"
                            data-test="report-preset-{{ $preset }}"
                        >{{ __('customers.report.presets.'.$preset) }}</flux:button>
                    @endforeach
                </div>

                <form wire:submit="applyRange" class="flex flex-wrap items-end gap-3">
                    <flux:input type="date" size="sm" wire:model="draftFrom" :max="$today" :label="__('customers.report.range.from')" data-test="report-range-from" />
                    <flux:input type="date" size="sm" wire:model="draftTo" :max="$today" :label="__('customers.report.range.to')" data-test="report-range-to" />
                    <flux:button type="submit" size="sm" data-test="report-range-apply">{{ __('customers.report.range.apply') }}</flux:button>
                </form>
            </div>

            <flux:error name="range" data-test="report-range-error" />
            <flux:error name="granularity" />
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" wire:loading.class="opacity-60" wire:loading.attr="aria-busy" wire:target="{{ $loadingTargets }}" data-test="report-tiles">
            @foreach ($tileDefinitions as $tile => $definition)
                <div class="flex min-w-0 flex-col gap-1 rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-700 dark:bg-neutral-800/50">
                    <div class="flex items-center gap-1 text-sm text-neutral-500 dark:text-neutral-400">
                        <span>{{ __('customers.report.kpi.'.$definition) }}</span>
                        <flux:tooltip position="top">
                            <button type="button" class="cursor-help rounded-full" aria-label="{{ __('customers.report.kpi.definitions.'.$definition) }}" data-test="report-definition-{{ $tile }}">
                                <flux:icon.information-circle class="size-4" />
                            </button>
                            <flux:tooltip.content>{{ __('customers.report.kpi.definitions.'.$definition) }}</flux:tooltip.content>
                        </flux:tooltip>
                    </div>

                    @if ($tile === 'orders')
                        <span class="font-mono text-2xl font-semibold" data-test="report-kpi-orders">{{ $summary['orderCount'] }}</span>
                    @elseif ($tile === 'spent')
                        <x-money :amount="$summary['totalSpent']" class="break-words font-mono text-2xl font-semibold" data-test="report-kpi-spent" />
                        <p class="text-xs text-neutral-500 dark:text-neutral-400" data-test="report-kpi-collected">{{ __('customers.report.kpi.collected', ['amount' => '€ '.$summary['totalCollected']]) }}</p>
                    @elseif ($tile === 'average')
                        @if ($summary['averageSpend'] === null)
                            <span class="font-mono text-2xl font-semibold" data-test="report-kpi-average">—</span>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('customers.report.kpi.average_none') }}</p>
                        @else
                            <x-money :amount="$summary['averageSpend']" class="break-words font-mono text-2xl font-semibold" data-test="report-kpi-average" />
                        @endif
                    @else
                        <div class="flex flex-wrap items-baseline gap-x-2">
                            <x-money
                                :amount="$summary['owedNow']"
                                @class(['break-words font-mono text-2xl', 'font-bold text-amber-700 dark:text-amber-400' => $owesMoney, 'font-semibold' => ! $owesMoney])
                                data-test="report-kpi-debt"
                            />
                            @if ($owesMoney)
                                <span class="text-sm font-medium text-amber-700 dark:text-amber-400" data-test="report-kpi-owed">{{ __('customers.report.kpi.owed') }}</span>
                            @endif
                        </div>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400" data-test="report-kpi-debt-range">{{ __('customers.report.kpi.debt_in_range', ['amount' => '€ '.$summary['debtInRange']]) }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        <p class="sr-only" aria-live="polite" data-test="report-summary">{{ __('customers.report.summary_sentence', [
            'from' => $periodFrom,
            'to' => $periodTo,
            'orders' => $summary['orderCount'],
            'spent' => '€ '.$summary['totalSpent'],
            'average' => $summary['averageSpend'] === null ? '—' : '€ '.$summary['averageSpend'],
            'owed' => '€ '.$summary['owedNow'],
        ]) }}</p>

        <livewire:customers.report-chart
            :customer-id="$customerId"
            :from="$from"
            :to="$to"
            :granularity="$granularity"
            :has-orders="$summary['orderCount'] > 0"
            :key="'chart-'.$granularity.$from.$to.'-'.$revision"
            lazy
        />

        <section class="flex min-w-0 flex-col gap-3 {{ $cardClasses }}" wire:loading.class="opacity-60" wire:loading.attr="aria-busy" wire:target="{{ $loadingTargets }}">
            <h3 class="text-base font-semibold">{{ __('customers.report.table.title') }}</h3>

            @if ($summary['orders'] === [])
                <flux:text>{{ __('customers.report.table.empty') }}</flux:text>
            @else
                @if ($summary['ordersTruncated'])
                    <flux:text data-test="report-orders-truncated">{{ __('customers.report.table.truncated', ['shown' => count($summary['orders']), 'total' => $summary['orderCount']]) }}</flux:text>
                @endif

                <div class="overflow-x-auto" data-test="report-orders-table">
                    <flux:table>
                        <flux:table.columns>
                            @foreach (['order', 'date', 'status', 'payment', 'total', 'billable', 'debt'] as $column)
                                <flux:table.column>{{ __('customers.report.table.'.$column) }}</flux:table.column>
                            @endforeach
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($summary['orders'] as $order)
                                <flux:table.row :key="$order['id']" data-test="report-orders-row-{{ $order['id'] }}">
                                    <flux:table.cell>
                                        <flux:link :href="route('orders.show', $order['id'])" wire:navigate>{{ $order['orderNumber'] }}</flux:link>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $order['createdAt']->format('d/m/Y H:i') }}</flux:table.cell>
                                    <flux:table.cell><x-order-status-badge :status="$order['status']->value" /></flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge
                                            :color="match ($order['paymentStatus']->value) {
                                                'pending_payment' => 'amber',
                                                'partially_paid' => 'orange',
                                                'paid' => 'lime',
                                                'partially_refunded' => 'blue',
                                                'refunded' => 'zinc',
                                                default => 'zinc',
                                            }"
                                        >{{ __('orders.payment_statuses.'.$order['paymentStatus']->value) }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell><x-money :amount="$order['total']" /></flux:table.cell>
                                    <flux:table.cell><x-money :amount="$order['billable']" /></flux:table.cell>
                                    <flux:table.cell>
                                        <x-money :amount="$order['debt']" @class(['font-medium text-amber-700 dark:text-amber-400' => bccomp($order['debt'], '0', 2) > 0]) />
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </section>
    @endif
</div>
