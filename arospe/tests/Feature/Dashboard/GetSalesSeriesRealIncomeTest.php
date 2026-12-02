<?php

// Story 0106a (T-17..T-22, FD-11, FD-12) -- the dashboard's Real income is the sum of what was actually collected: the
// stored `orders.collected_amount` over the non-cancelled orders in the selected statuses, in ONE aggregate query, bucketed
// by `orders.created_at`. Sales, the orders series, the bucketing, the statuses filter and the cancelled exclusion do not
// change. Helpers are prefixed `realIncome` (global helpers collide across the Dashboard test files).

use App\Actions\Dashboard\GetSalesSeries;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Dashboard\DashboardUi as Ui;
use Tests\Support\Dashboard\DomainQueryLog;
use Tests\Support\Dashboard\SalesOverviewUi as Sales;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create();
    $actor->givePermissionTo('orders.view');
    $this->actingAs($actor);
});

function realIncomeDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'Europe/Madrid');
}

/**
 * An order with an explicit Madrid wall-time created_at and an explicit stored collected amount.
 */
function realIncomeOrder(string $createdAt, string $total, PaymentStatus $payment, string $collected, OrderStatus $status = OrderStatus::Delivered, string $refunded = '0.00'): Order
{
    return Order::factory()->state([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
        'subtotal' => $total,
        'total' => $total,
        'status' => $status,
        'payment_status' => $payment,
        'refunded_amount' => $refunded,
        'collected_amount' => $collected,
    ])->create();
}

/**
 * @param  array<int, OrderStatus>|null  $statuses
 * @return array<string, mixed>
 */
function realIncomeSeries(string $from = '2026-05-01', string $to = '2026-05-01', ?array $statuses = null, SalesGranularity $granularity = SalesGranularity::Day): array
{
    return app(GetSalesSeries::class)($granularity, realIncomeDay($from), realIncomeDay($to), $statuses);
}

// T-17
test('Real income is the sum of collected_amount over the non-cancelled orders of the day, while Sales and the orders count are unchanged (T-17, FD-11)', function () {
    $day = '2026-05-01 10:00:00';
    // pending payment, nothing collected
    realIncomeOrder($day, '1000.00', PaymentStatus::PendingPayment, '0.00', OrderStatus::Pending);
    // a factory-built PendingPayment order (fulfilment status Pending) that already holds a collected 600.00 invoice
    // (arranged without the derivation), as a PendingPayment row after an undo elsewhere can look
    realIncomeOrder($day, '1000.00', PaymentStatus::PendingPayment, '600.00', OrderStatus::Pending);
    // partially paid, 600.00 collected
    realIncomeOrder($day, '1000.00', PaymentStatus::PartiallyPaid, '600.00', OrderStatus::Pending);
    // settled through the shortcut
    realIncomeOrder($day, '1000.00', PaymentStatus::Paid, '1000.00');
    // legacy paid
    realIncomeOrder($day, '1000.00', PaymentStatus::Paid, '1000.00');
    // legacy partially refunded: backfilled total - refunded
    realIncomeOrder($day, '1000.00', PaymentStatus::PartiallyRefunded, '900.00', OrderStatus::Delivered, '100.00');
    // legacy fully refunded and auto-cancelled (production shape) with 600.00 backfilled: contributes 0
    realIncomeOrder($day, '1000.00', PaymentStatus::Refunded, '600.00', OrderStatus::Cancelled, '400.00');
    // non-cancelled Refunded situation-10 order with 50.00 shipping collected: contributes 50.00 (FD-11 intended difference)
    realIncomeOrder($day, '1000.00', PaymentStatus::Refunded, '50.00', OrderStatus::Delivered, '950.00');
    // cancelled with 100.00 collected: excluded
    realIncomeOrder($day, '1000.00', PaymentStatus::PendingPayment, '100.00', OrderStatus::Cancelled);

    $default = realIncomeSeries();
    $all = realIncomeSeries(statuses: OrderStatus::cases());

    expect($default['totalIncome'])->toBe('4150.00')
        ->and($default['points'][0]['income'])->toBe('4150.00')
        ->and($default['totalSales'])->toBe('7000.00')
        ->and($all['totalIncome'])->toBe('4150.00')
        ->and($all['totalSales'])->toBe('9000.00');
});

test('a non-cancelled orders status filter leaves Sales and orders series exactly as before (T-17)', function () {
    realIncomeOrder('2026-05-01 10:00:00', '1000.00', PaymentStatus::PartiallyPaid, '600.00', OrderStatus::Pending);

    $series = realIncomeSeries();

    expect($series['totalSales'])->toBe('1000.00')
        ->and($series['points'][0]['sales'])->toBe('1000.00')
        ->and($series['points'][0]['income'])->toBe('600.00');
});

// T-18
test('for a seeded random set of 50 production-shaped legacy orders the new income equals the old total - refunded expression (T-18, FD-11)', function () {
    mt_srand(1806);
    $oldIncome = [];
    $expectedSales = '0.00';

    foreach (range(1, 50) as $i) {
        $payment = [PaymentStatus::PendingPayment, PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded][mt_rand(0, 3)];
        // Production never leaves a non-cancelled Refunded order: a fully refunded order is auto-cancelled (N-8).
        $status = $payment === PaymentStatus::Refunded ? OrderStatus::Cancelled : OrderStatus::cases()[mt_rand(0, 3)];
        $total = number_format(mt_rand(100, 99999) / 100, 2, '.', '');
        $refunded = match ($payment) {
            PaymentStatus::Refunded => $total,
            PaymentStatus::PartiallyRefunded => number_format(mt_rand(1, (int) bcmul($total, '100', 0) - 1) / 100, 2, '.', ''),
            default => '0.00',
        };
        $collected = $payment === PaymentStatus::PendingPayment ? '0.00' : bcsub($total, $refunded, 2);
        $day = '2026-05-0'.mt_rand(1, 5);

        realIncomeOrder($day.' 10:00:00', $total, $payment, $collected, $status, $refunded);

        $expectedSales = bcadd($expectedSales, $total, 2);
        $old = in_array($payment, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true) && $status !== OrderStatus::Cancelled ? bcsub($total, $refunded, 2) : '0.00';
        $oldIncome[$day] = bcadd($oldIncome[$day] ?? '0.00', $old, 2);
    }

    $series = realIncomeSeries('2026-05-01', '2026-05-05', OrderStatus::cases());

    $bucketed = array_column($series['points'], 'income', 'bucket');
    ksort($bucketed);
    ksort($oldIncome);

    expect($bucketed)->toBe($oldIncome, 'per-bucket income differs from the old expression')
        ->and($series['totalIncome'])->toBe(array_reduce($oldIncome, fn (string $carry, string $day): string => bcadd($carry, $day, 2), '0.00'))
        ->and($series['totalSales'])->toBe($expectedSales);
});

// T-19
test('an order created on day 1 and collected on day 3 counts in day 1\'s bucket (T-19)', function () {
    $order = realIncomeOrder('2026-05-01 10:00:00', '1000.00', PaymentStatus::Paid, '1000.00');
    // The collection moment lives on the invoice and must never move income: an invoice collected two days later.
    Invoice::factory()->standard()->forOrder($order)->collected()->create(['total' => '1000.00', 'collected_at' => '2026-05-03 12:00:00']);

    $series = realIncomeSeries('2026-05-01', '2026-05-03');

    expect(array_column($series['points'], 'income'))->toBe(['1000.00', '0.00', '0.00']);
});

// T-20
test('the status filter drops the excluded statuses and a partially paid order contributes exactly what was collected (T-20)', function (array $statuses, string $sales, string $income) {
    realIncomeOrder('2026-05-01 10:00:00', '1000.00', PaymentStatus::PartiallyPaid, '250.00', OrderStatus::Pending);
    realIncomeOrder('2026-05-01 10:00:00', '400.00', PaymentStatus::Paid, '400.00', OrderStatus::Delivered);
    realIncomeOrder('2026-05-01 10:00:00', '300.00', PaymentStatus::PendingPayment, '0.00', OrderStatus::Processing);

    $series = realIncomeSeries(statuses: $statuses);

    expect($series['totalSales'])->toBe($sales)
        ->and($series['totalIncome'])->toBe($income);
})->with([
    'pending only: the partial collection' => [[OrderStatus::Pending], '1000.00', '250.00'],
    'delivered only' => [[OrderStatus::Delivered], '400.00', '400.00'],
    'processing only: nothing collected' => [[OrderStatus::Processing], '300.00', '0.00'],
    'pending and delivered' => [[OrderStatus::Pending, OrderStatus::Delivered], '1400.00', '650.00'],
]);

// T-21
test('Real income reads the stored collected_amount, not total - refunded_amount: a refund after collection leaves it as stored (T-21)', function () {
    // Story 0107's correctives lower collected_amount through SyncOrderCollection; income always equals whatever is stored, never a derived value.
    realIncomeOrder('2026-05-01 10:00:00', '1000.00', PaymentStatus::PartiallyRefunded, '700.00', OrderStatus::Delivered, '100.00');

    expect(realIncomeSeries()['totalIncome'])->toBe('700.00');
});

test('income is one aggregate query on orders with no join, however many orders exist (T-22)', function () {
    foreach (range(1, 8) as $i) {
        realIncomeOrder('2026-05-0'.(($i % 3) + 1).' 10:00:00', '10.00', PaymentStatus::PartiallyPaid, '4.00', OrderStatus::Pending);
    }

    $counts = DomainQueryLog::capture(fn () => realIncomeSeries('2026-05-01', '2026-05-03'));

    expect($counts['orders'])->toBe(1)
        ->and(DomainQueryLog::total($counts))->toBe(1);
});

// T-22
test('the KPI strip derives the income, the collected percent and the hint from the collected amounts (T-22)', function () {
    Sales::today();
    Sales::order('2026-06-10 10:00:00', '1000.00', OrderStatus::Pending, PaymentStatus::PartiallyPaid);
    Order::query()->update(['collected_amount' => '250.00']);

    $html = Sales::component()->html();

    expect(Sales::kpi($html, 'income'))->toBe('€ 250.00')
        ->and(Ui::text($html, 'sales-kpi-collected'))->toBe(__('dashboard.sales.kpi.collected', ['percent' => '25']))
        ->and(Ui::present($html, 'sales-kpi-income-hint'))->toBeFalse();
});

test('the hint shows only while sales exist and nothing is collected, and reads that income counts once invoices are collected (T-22, FD-12)', function () {
    Sales::today();
    Sales::order('2026-06-10 10:00:00', '100.00', OrderStatus::Pending, PaymentStatus::PendingPayment);

    $html = Sales::component()->html();

    expect(Ui::text($html, 'sales-kpi-income-hint'))->toBe(__('dashboard.sales.kpi.income_hint'))
        ->and(__('dashboard.sales.kpi.income_hint'))->toBe('Income is counted once invoices are collected')
        ->and(__('dashboard.sales.kpi.income_hint', [], 'es'))->not->toBe(__('dashboard.sales.kpi.income_hint', [], 'en'));
});

test('the income definition still says the money is actually collected, net of refunds (FD-12)', function () {
    expect(__('dashboard.sales.kpi.income_definition', [], 'en'))->toBe('Money actually collected in the period, net of refunds.');
});
