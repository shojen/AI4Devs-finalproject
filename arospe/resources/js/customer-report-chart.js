// Story 0112 -- the chart of the customer report (App\Livewire\Customers\ReportChart).
//
// Livewire mounts a new component for every period, so the chart is created once from its config and
// destroyed with it; it is never updated in place. The instance lives in a closure, never on `this`:
// Alpine would wrap it in a reactive Proxy, which loops inside Chart.js.
//
// Testability contract: the canvas carries `data-chart-ready="true"` and `chartInstance`, and every
// creation increments `window.__customerReportChartCreations`.

import { isAnimationDisabled, loadChartJs, makeCurrencyFormat, readToken } from './chart-support';

const SERIES = ['spent', 'collected', 'debt'];

/**
 * Colours a chart, or a config about to become one. The hover colour is set too: Chart.js derives it
 * from the background, and cannot parse the tokens' oklch() values.
 */
const applyTheme = (chart) => {
    const text = readToken('--chart-text');
    const grid = readToken('--chart-grid');

    chart.data.datasets.forEach((dataset, index) => {
        dataset.borderColor = dataset.backgroundColor = dataset.hoverBackgroundColor = readToken(`--chart-${SERIES[index]}`);
    });
    chart.options.plugins.legend.labels.color = text;

    for (const axis of ['x', 'y']) {
        chart.options.scales[axis].ticks.color = text;
        chart.options.scales[axis].grid.color = grid;
    }
};

const makeConfig = ({ payload, strings }) => {
    const format = makeCurrencyFormat(payload.locale);

    return {
        type: 'bar',
        data: {
            labels: payload.labels,
            datasets: [
                { label: strings.spent, data: payload.spent, pointStyle: 'circle', order: 1 },
                { label: strings.collected, data: payload.collected, pointStyle: 'triangle', order: 1 },
                // Drawn over the bars, told apart by its dashes and square markers as well as its colour.
                {
                    type: 'line',
                    label: strings.debt,
                    data: payload.debt,
                    borderDash: [6, 4],
                    pointStyle: 'rect',
                    pointRadius: 3,
                    tension: 0,
                    order: 0,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: isAnimationDisabled() ? false : { duration: 400 },
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { ticks: { maxRotation: 0, autoSkip: true }, grid: {} },
                y: { beginAtZero: true, ticks: { callback: (value) => format.tick.format(value) }, grid: {} },
            },
            plugins: {
                legend: { labels: { usePointStyle: true, sort: (a, b) => a.datasetIndex - b.datasetIndex } },
                tooltip: {
                    itemSort: (a, b) => a.datasetIndex - b.datasetIndex,
                    callbacks: {
                        label: (context) => `${context.dataset.label}: ${format.full.format(context.parsed.y)}`,
                    },
                },
            },
        },
    };
};

// The address of the report whose data table is open: a redraw mounts a new chart, and the table the user
// is reading must not close with the old one.
let openDataPath = null;

document.addEventListener('alpine:init', () => {
    window.Alpine.data('customerReportChart', () => {
        let chart = null;
        let observer = null;
        let isDestroyed = false;

        return {
            isEmpty: false,

            init() {
                const config = JSON.parse(this.$refs.config.dataset.config);

                this.isEmpty = config.isEmpty;
                this.$refs.data.open = openDataPath === window.location.pathname;

                loadChartJs().then((Chart) => {
                    // destroy() may have run while the chunk was loading.
                    if (isDestroyed) {
                        return;
                    }

                    const canvas = this.$refs.canvas;

                    const chartConfig = makeConfig(config);

                    applyTheme(chartConfig);
                    chart = new Chart(canvas, chartConfig);

                    window.__customerReportChartCreations = (window.__customerReportChartCreations ?? 0) + 1;
                    canvas.chartInstance = chart;
                    canvas.dataset.chartReady = 'true';

                    // The theme switch toggles the `dark` class on <html>; the tokens flip with it.
                    // Not update('none'): that mode skips the options the bars share, so they would
                    // keep their old colour.
                    observer = new MutationObserver(() => {
                        applyTheme(chart);
                        chart.update();
                    });
                    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
                });
            },

            rememberData() {
                openDataPath = this.$refs.data.open ? window.location.pathname : null;
            },

            destroy() {
                isDestroyed = true;
                observer?.disconnect();

                if (chart !== null) {
                    const { canvas } = chart;

                    chart.destroy();
                    delete canvas.chartInstance;
                    delete canvas.dataset.chartReady;
                    chart = null;
                }
            },
        };
    });
});
