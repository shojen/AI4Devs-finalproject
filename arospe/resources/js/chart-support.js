// Story 0112 -- small Chart.js helpers for a chart that is created once and never updated in place
// (resources/js/customer-report-chart.js). The dashboard's sales-chart.js keeps its own copies.

let chartJsPromise = null;

/**
 * Loads Chart.js as its own chunk, once, registering only what mixed bar/line charts use.
 */
export const loadChartJs = () => {
    chartJsPromise ??= import('chart.js').then(({
        Chart, LineController, LineElement, PointElement, BarController, BarElement,
        CategoryScale, LinearScale, Tooltip, Legend,
    }) => {
        Chart.register(
            LineController, LineElement, PointElement, BarController, BarElement,
            CategoryScale, LinearScale, Tooltip, Legend,
        );

        return Chart;
    });

    return chartJsPromise;
};

export const readToken = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

export const isAnimationDisabled = () => document.documentElement.dataset.testing !== undefined
    || window.matchMedia('(prefers-reduced-motion: reduce)').matches;

export const makeCurrencyFormat = (locale) => {
    const options = { style: 'currency', currency: 'EUR' };

    return {
        full: new Intl.NumberFormat(locale, options),
        tick: new Intl.NumberFormat(locale, { ...options, maximumFractionDigits: 0 }),
    };
};
