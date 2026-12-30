<?php

// Story 0111 (T-20, T-21, T-28; FD-2, FD-9) -- the query budget (constant however many orders), the shape of the
// SQL (bound inputs, sargable range) and the read-only, unrouted architecture of the report side.

use App\Actions\Customers\CustomerReportQuery;
use App\Actions\Customers\GetCustomerReportSeries;
use App\Actions\Customers\GetCustomerReportSummary;
use App\Enums\OrderStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Customers\CustomerReport as Report;
use Tests\Support\Dashboard\DomainQueryLog;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Report::manager();
});

/**
 * Every statement run during the callback that names the orders table: its SQL (lower-cased) and its bindings.
 *
 * @return list<array{sql: string, bindings: list<mixed>}>
 */
function reportOrderStatements(callable $callback): array
{
    $statements = [];
    $recording = true;

    DB::listen(function (QueryExecuted $query) use (&$statements, &$recording): void {
        if ($recording && preg_match('/\b(from|join)\s+[`"]?orders\b/i', $query->sql) === 1) {
            $statements[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
        }
    });

    try {
        $callback();
    } finally {
        $recording = false;
    }

    return $statements;
}

// T-20
it('issues the same number of domain queries with 50 and with 500 orders, and reads no relation table', function (string $action, int $expected) {
    $counts = [];

    foreach ([50, 500] as $orders) {
        $customer = Customer::factory()->create();
        Report::insertOrders($customer, $orders, '1.00', '2026-05-30 12:00:00', 60);

        $counts[$orders] = DomainQueryLog::statements(fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'));

        $relations = DomainQueryLog::capture(
            fn () => Report::run($action, $customer, '2026-05-01', '2026-05-31'),
            ['order_items', 'order_payments', 'invoices', 'invoice_lines', 'refunds', 'payment_methods', 'products', 'sales_regions'],
        );

        expect(DomainQueryLog::total($relations))->toBe(0);
    }

    expect($counts)->toBe([50 => $expected, 500 => $expected]);
})->with([
    'summary: the customer re-read, one aggregate, one list' => ['summary', 3],
    'series: the customer re-read and one GROUP BY aggregate' => ['series', 2],
]);

// T-21
it('binds the customer and the dates, never interpolating input, and keeps the range sargable', function () {
    $customer = Customer::factory()->create();
    Report::insertOrders($customer, 3, '5.00', '2026-05-10 12:00:00', 60);

    $summaryStatements = reportOrderStatements(fn () => Report::summary($customer, '2026-05-01', '2026-05-31'));
    $seriesStatements = reportOrderStatements(fn () => Report::series($customer, SalesGranularity::Month, '2026-05-01', '2026-05-31'));

    expect($summaryStatements)->toHaveCount(2)
        ->and($seriesStatements)->toHaveCount(1);

    foreach ([...$summaryStatements, ...$seriesStatements] as $statement) {
        expect($statement['sql'])->not->toContain($customer->id)
            ->and($statement['sql'])->not->toContain('2026-05')
            ->and($statement['bindings'])->toContain($customer->id)
            ->and($statement['bindings'])->toContain(OrderStatus::Cancelled->value);

        foreach (OrderStatus::cases() as $status) {
            expect($statement['sql'])->not->toContain("'{$status->value}'");
        }
    }

    foreach ([...$summaryStatements, ...$seriesStatements] as $statement) {
        $where = preg_replace('/\s+(group by|order by|limit)\b.*$/s', '', substr($statement['sql'], (int) strpos($statement['sql'], ' where ')));
        $isSummaryAggregate = str_contains($statement['sql'], 'sum(') && ! str_contains($statement['sql'], 'group by');

        if ($isSummaryAggregate) {
            // Owed now must read every counted order, so the aggregate's WHERE has no date predicate.
            expect($where)->not->toContain('created_at');

            continue;
        }

        expect($where)->toMatch('/`?created_at`?\s*>=\s*\?/')
            ->and($where)->toMatch('/`?created_at`?\s*<\s*\?/')
            ->and($where)->not->toMatch('/\w\(\s*`?created_at/');
    }
});

// T-28
it('writes nothing: a read of the report changes no row', function () {
    $mix = Report::mix();
    $before = [DB::table('orders')->count(), DB::table('customers')->count(), DB::table('orders')->max('updated_at')];

    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    Report::summary($mix['customer'], '2026-05-01', '2026-05-31');
    Report::series($mix['customer'], SalesGranularity::Day, '2026-05-01', '2026-05-31');

    expect($writes)->toBe([])
        ->and([DB::table('orders')->count(), DB::table('customers')->count(), DB::table('orders')->max('updated_at')])->toBe($before);
});

it('has no write call in the report classes', function (string $class) {
    $source = (string) file_get_contents((new ReflectionClass($class))->getFileName());

    expect($source)->not->toMatch('/->(save|delete|forceDelete|restore|update|insert|upsert|increment|decrement|forceFill|fill)\s*\(/')
        ->and($source)->not->toMatch('/::(create|forceCreate|insert|updateOrCreate|firstOrCreate)\s*\(/')
        ->and($source)->not->toContain('DB::transaction');
})->with([GetCustomerReportSummary::class, GetCustomerReportSeries::class, CustomerReportQuery::class]);

it('lets only the two report actions use CustomerReportQuery', function () {
    $users = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'CustomerReportQuery')) {
            $users[] = str_replace(base_path('app').'/', '', $file->getPathname());
        }
    }

    sort($users);

    expect($users)->toBe([
        'Actions/Customers/CustomerReportQuery.php',
        'Actions/Customers/GetCustomerReportSeries.php',
        'Actions/Customers/GetCustomerReportSummary.php',
    ]);
});

it('binds the customer by model, as the first parameter of each action', function (string $class) {
    $parameter = (new ReflectionMethod($class, '__invoke'))->getParameters()[0];

    expect($parameter->getName())->toBe('customer')
        ->and((string) $parameter->getType())->toBe(Customer::class);
})->with([GetCustomerReportSummary::class, GetCustomerReportSeries::class]);

it('is used, outside the actions, only by the two components of the report screen (story 0112)', function () {
    $needles = ['GetCustomerReportSummary', 'GetCustomerReportSeries', 'CustomerReportQuery'];
    $hits = [];

    foreach (['routes', 'app/Http', 'app/Livewire', 'resources/views'] as $directory) {
        if (! is_dir(base_path($directory))) {
            continue;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $source = (string) file_get_contents($file->getPathname());

            foreach ($needles as $needle) {
                if (str_contains($source, $needle)) {
                    $hits[] = str_replace(base_path().'/', '', $file->getPathname()).' -> '.$needle;
                }
            }
        }
    }

    sort($hits);

    expect($hits)->toBe([
        'app/Livewire/Customers/Report.php -> GetCustomerReportSummary',
        'app/Livewire/Customers/ReportChart.php -> GetCustomerReportSeries',
    ]);
});
