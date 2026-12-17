<?php

// Story 0109a D-4 (FD-8) -- the batch forms run at most four statements over the invoicing tables
// (orders, customers, invoices, invoice_deliveries, invoice_settings) whatever the number of orders, read the
// send throttle through one cache read, never write the application cache, and give what `__invoke` gives.

use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Cache\RateLimiter as LimiterService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Tests\Support\Dashboard\DomainQueryLog;
use Tests\Support\Invoices\Describing;

beforeEach(function () {
    Describing::prepare();
});

/**
 * Use the database cache store (production's default) for the limiter, as `.env.example` does.
 */
function useTheDatabaseCache(): void
{
    config(['cache.default' => 'database']);
    app(CacheManager::class)->forgetDriver('database');
    app()->forgetInstance(LimiterService::class);
    Facade::clearResolvedInstance(LimiterService::class);
}

it('runs at most four invoicing statements in forOrders, for 1 and for 30 orders', function (int $count) {
    $orders = Describing::crowd($count, min(3, $count));
    $describer = app(DescribeOrderInvoicing::class);

    $statements = DomainQueryLog::statements(fn () => $describer->forOrders($orders), DomainQueryLog::INVOICING_TABLES);
    $result = $describer->forOrders($orders);

    expect($statements)->toBeLessThanOrEqual(4)
        ->and($result)->toHaveCount($count)
        ->and(array_keys($result))->toEqualCanonicalizing($orders->modelKeys());
})->with([1, 30]);

it('runs at most four invoicing statements in forInvoices, from models and from ids, for 1 and for 30 orders', function (int $count) {
    Describing::crowd($count, min(3, $count));
    $models = Invoice::query()->get();
    $ids = $models->modelKeys();
    $describer = app(DescribeOrderInvoicing::class);

    $fromModels = DomainQueryLog::statements(fn () => $describer->forInvoices($models), DomainQueryLog::INVOICING_TABLES);
    $fromIds = DomainQueryLog::statements(fn () => $describer->forInvoices($ids), DomainQueryLog::INVOICING_TABLES);

    expect($fromModels)->toBeLessThanOrEqual(4)
        ->and($fromIds)->toBeLessThanOrEqual(4)
        ->and($describer->forInvoices($ids))->toHaveCount($count);
})->with([1, 30]);

it('gives, slice by slice, what __invoke gives for each order and invoice', function () {
    $orders = Describing::crowd(6, 2);
    $describer = app(DescribeOrderInvoicing::class);
    $batch = $describer->forOrders($orders);
    $invoiceRows = $describer->forInvoices(Invoice::query()->get());

    foreach ($orders as $order) {
        $single = $describer(Order::query()->findOrFail($order->id));

        expect($batch[$order->id]['send'])->toBe(Arr::except($single['send'], ['recipientEmail', 'attachmentCount']))
            ->and($batch[$order->id]['markPaid'])->toBe($single['markPaid']);

        foreach ($single['invoices'] as $row) {
            expect($invoiceRows[$row['id']])->toEqual(Arr::only($row, ['canSend', 'sendReasonKey', 'canCollect', 'collectReasonKey', 'canUndo', 'undoReasonKey', 'lastDelivery']));
        }
    }

    expect(collect($batch)->pluck('send.reasonKey')->filter(fn (?string $key): bool => $key === 'invoices.errors.send_throttled'))->toHaveCount(2);
});

it('reads the throttle with one cache SELECT and writes nothing to the application cache, with the database store', function (int $count) {
    useTheDatabaseCache();
    $orders = Describing::crowd($count, min(3, $count));
    $invoices = Invoice::query()->get();
    $describer = app(DescribeOrderInvoicing::class);

    $writes = 0;
    foreach ([KeyWritten::class, KeyForgotten::class, WritingKey::class, ForgettingKey::class, WritingManyKeys::class] as $event) {
        Event::listen($event, function () use (&$writes): void {
            $writes++;
        });
    }

    $cacheSelects = [];
    DB::listen(function ($query) use (&$cacheSelects): void {
        if (preg_match('/^\s*select\b.*\bfrom\s+[`"]?cache[`"]?(\s|$)/is', $query->sql) === 1) {
            $cacheSelects[] = $query->sql;
        }
    });

    $describer->forOrders($orders);
    $afterOrders = count($cacheSelects);
    $describer->forInvoices($invoices);
    $afterInvoices = count($cacheSelects) - $afterOrders;
    $describer($orders->first());
    $afterInvoke = count($cacheSelects) - $afterOrders - $afterInvoices;

    expect($afterOrders)->toBeLessThanOrEqual(1)
        ->and($afterInvoices)->toBeLessThanOrEqual(1)
        ->and($afterInvoke)->toBeLessThanOrEqual(1)
        ->and($writes)->toBe(0);
})->with([1, 30]);
