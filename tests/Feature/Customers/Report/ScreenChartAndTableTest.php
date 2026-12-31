<?php

// Story 0112 -- the chart's payload and text twin, the orders table and the translations (T-15, T-16, T-20, T-21).

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Arr;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Customers\CustomerReportUi as Ui;
use Tests\Support\Dashboard\DashboardUi as Dom;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
    Ui::today();
});

// T-15
it('hands the chart the zero-filled series, which adds up to the tiles', function () {
    ['customer' => $customer] = Ui::fixture();
    $series = Report::series($customer);
    $html = Ui::component($customer)->html();
    $payload = Ui::config($html)['payload'];

    expect($payload['labels'])->toHaveCount(30)
        ->and($payload['labels'][0])->toBe('17 Oct')
        ->and($payload['labels'][29])->toBe('15 Nov')
        ->and($payload['granularity'])->toBe('day')
        ->and($payload['locale'])->toBe('en');

    foreach (['spent' => 360.0, 'collected' => 150.0, 'debt' => 210.0] as $key => $total) {
        expect($payload[$key])->toEqual(array_map(fn (array $point): float => (float) $point[$key], $series['points']))
            ->and(array_sum($payload[$key]))->toEqual($total);
    }
});

it('labels months in the language of the administrator', function () {
    app()->setLocale('es');

    $payload = Ui::config(Ui::chart(Ui::fixture()['customer'], '2026-01-01', '2026-02-28', 'month')->html())['payload'];

    expect($payload['labels'])->toBe(['ene 2026', 'feb 2026'])->and($payload['locale'])->toBe('es');
});

it('escapes a customer name that carries markup', function () {
    $customer = Customer::factory()->create(['name' => '<script>alert(1)</script>']);
    Report::order($customer, '2026-11-10 10:00:00');

    $this->get(route('customers.report', $customer))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
});

// T-16
it('prints the chart as a real table outside the canvas', function () {
    ['customer' => $customer] = Ui::fixture();
    $html = Ui::component($customer)->html();
    $rows = Ui::chartRows($html);
    preg_match('/<details[^>]*data-test="report-chart-data".*?<\/details>/s', $html, $details);

    expect(Dom::attribute($html, 'report-chart-canvas', 'aria-hidden'))->toBe('true')
        ->and($details[0])->toContain('<caption')->toContain('scope="col"')->toContain('scope="row"')->toContain(__('customers.report.chart.data_toggle'))
        ->and($details[0])->not->toContain('wire:ignore')
        ->and($rows)->toHaveCount(30)
        ->and($rows['2026-11-13'])->toBe(['13 Nov', '€ 200.00', '€ 50.00', '€ 150.00'])
        ->and($rows['2026-11-14'])->toBe(['14 Nov', '€ 0.00', '€ 0.00', '€ 0.00']);
});

it('announces the figures in one sentence', function () {
    $html = Ui::component(Ui::fixture()['customer'])->html();

    expect(Dom::attribute($html, 'report-summary', 'aria-live'))->toBe('polite')
        ->and(Dom::text($html, 'report-summary'))->toContain('October 17, 2026')->toContain('360.00')->toContain('120.00')->toContain('250.00');
});

// T-20
it('has every report string in both languages, with the same placeholders', function () {
    $en = Arr::dot((require lang_path('en/customers.php'))['report']);
    $es = Arr::dot((require lang_path('es/customers.php'))['report']);

    expect(array_keys($es))->toBe(array_keys($en));

    foreach ($en as $key => $text) {
        preg_match_all('/:\w+/', $text, $enPlaceholders);
        preg_match_all('/:\w+/', $es[$key], $esPlaceholders);

        expect($es[$key])->not->toBe('')->and($esPlaceholders[0])->toEqualCanonicalizing($enPlaceholders[0], $key);
    }
});

it('renders in Spanish without a missing key', function () {
    app()->setLocale('es');

    $html = Ui::component(Ui::fixture()['customer'])->html();

    expect($html)->not->toContain('customers.report.')->toContain('Gasto total');
});

// T-21
it('lists the orders newest first, linked, with their status, payment and debt', function () {
    ['customer' => $customer, 'orders' => $orders] = Ui::fixture();
    $html = Ui::component($customer)->html();

    expect(Ui::orderIds($html))->toBe([$orders['partial']->id, $orders['unpaid']->id, $orders['paid']->id]);

    $row = Dom::text($html, 'report-orders-row-'.$orders['partial']->id);

    expect($row)->toContain($orders['partial']->order_number)
        ->toContain('13/11/2026')
        ->toContain(OrderStatus::Processing->label())
        ->toContain(__('orders.payment_statuses.'.PaymentStatus::PartiallyPaid->value))
        ->toContain('€ 200.00')
        ->toContain('€ 150.00')
        ->and($html)->toContain(route('orders.show', $orders['partial']));
});

// Story 0115 (T-3) -- characterization of the payment cell before and after its move into <x-payment-status-badge>.
it('keeps the colour and label of the payment cell in both languages', function (PaymentStatus $status, string $colour, string $en, string $es) {
    $customer = Customer::factory()->create();
    $order = Report::order($customer, '2026-11-10 10:00:00', '100.00', OrderStatus::Shipped, $status);
    $badges = fn (): array => Ui::rowBadges(Ui::component($customer)->html(), $order);

    expect($badges())->toBe([['colour' => 'amber', 'label' => 'Shipped'], ['colour' => $colour, 'label' => $en]]);

    app()->setLocale('es');
    expect($badges())->toBe([['colour' => 'amber', 'label' => 'Enviado'], ['colour' => $colour, 'label' => $es]]);
})->with([
    'pending payment is amber' => [PaymentStatus::PendingPayment, 'amber', 'Pending payment', 'Pendiente de pago'],
    'partially paid is orange' => [PaymentStatus::PartiallyPaid, 'orange', 'Partially paid', 'Parcialmente pagado'],
    'paid is lime' => [PaymentStatus::Paid, 'lime', 'Paid', 'Pagado'],
    'partially refunded is blue' => [PaymentStatus::PartiallyRefunded, 'blue', 'Partially refunded', 'Parcialmente reembolsado'],
    'refunded is zinc' => [PaymentStatus::Refunded, 'zinc', 'Refunded', 'Reembolsado'],
]);

it('gives the series the same range and grouping as the screen', function () {
    ['customer' => $customer] = Ui::fixture();
    $series = Report::series($customer, SalesGranularity::Month, '2026-09-01', '2026-11-15');

    $html = Ui::component($customer, ['from' => '2026-09-01', 'to' => '2026-11-15', 'g' => 'month'])->html();

    expect(array_keys(Ui::chartRows($html)))->toBe(array_column($series['points'], 'bucket'))
        ->and(Ui::tiles($html)['spent'])->toBe('€ '.$series['totalSpent']);
});
