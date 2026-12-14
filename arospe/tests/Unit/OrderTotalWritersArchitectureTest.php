<?php

// Story 0108 (T-23b, FD-3) -- no code path may leave an order's collected amount above its billable amount, so every writer of
// `orders.total` is listed here: the order creation, the totals recalculation, and the two resolvers that must lock the order
// and call the shared hook. A new writer fails this test until it is reviewed and listed.

/**
 * Source files of the order-writing layers that assign a variable to a `'total'` key.
 *
 * @return list<string> Paths relative to app/, sorted.
 */
function orderTotalWriters(): array
{
    $root = dirname(__DIR__, 2).'/app';
    $writers = [];

    foreach (['Actions/Orders', 'Listeners', 'Jobs', 'Models', 'Http'] as $folder) {
        $directory = "{$root}/{$folder}";

        if (! is_dir($directory)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\'total\'\s*=>\s*\$/', (string) file_get_contents($file->getPathname())) === 1) {
                $writers[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    sort($writers);

    return $writers;
}

function orderSource(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/app/'.$relativePath);
}

test('the only writers of orders.total are the creation, the recalculation and the two resolvers (T-23b)', function () {
    expect(orderTotalWriters())->toBe([
        'Actions/Orders/CreateOrder.php',
        'Actions/Orders/RecalculateOrderTotals.php',
        'Actions/Orders/ResolveOrderTaxRegion.php',
        'Actions/Orders/ResolveVirtualOrderSalesRegion.php',
    ]);
});

test('every writer that changes an existing order calls the shared hook, and the resolvers lock the order they write (T-23b, FD-3)', function (string $writer) {
    $source = orderSource($writer);

    expect($source)->toContain('AfterOrderTotalsChanged');

    if (str_contains($writer, 'Resolve')) {
        expect($source)->toContain('lockForUpdate');
    }
})->with([
    'Actions/Orders/RecalculateOrderTotals.php',
    'Actions/Orders/ResolveOrderTaxRegion.php',
    'Actions/Orders/ResolveVirtualOrderSalesRegion.php',
]);

test('the three line actions call the edit guard before any stock movement (FD-2)', function (string $action) {
    $source = orderSource("Actions/Orders/{$action}.php");

    $called = preg_match('/ssertOrderEditKeepsCollectedCovered\)\(/', $source, $guard, PREG_OFFSET_CAPTURE);
    $moved = preg_match('/adjustOrderStock\)\(/', $source, $stock, PREG_OFFSET_CAPTURE);

    expect($called)->toBe(1)
        ->and($moved)->toBe(1)
        ->and($guard[0][1])->toBeLessThan($stock[0][1]);
})->with(['AddOrderItem', 'RemoveOrderItem', 'UpdateOrderItemQuantity']);
