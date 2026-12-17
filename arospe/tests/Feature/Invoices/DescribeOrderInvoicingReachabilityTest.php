<?php

// Story 0109a D-5 -- the describer is a hint for screens, never a guard: only the orders list, the order detail
// and (when they exist) the billing screens of 0110/0110a may use it. In particular no action enforces anything
// through it (enforcement stays in the actions, FD-1).

use App\Actions\Invoices\DescribeOrderInvoicing;

/**
 * @return list<string> the project-relative paths of every PHP/Blade file under the given folders that mention the class
 */
function filesMentioning(string $needle, string ...$folders): array
{
    $found = [];

    foreach ($folders as $folder) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! preg_match('/\.(php|blade\.php)$/', $file->getFilename())) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                $found[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }
    }

    sort($found);

    return $found;
}

it('exists as a constructor-free action with the three forms', function () {
    expect(class_exists(DescribeOrderInvoicing::class))->toBeTrue();

    $class = new ReflectionClass(DescribeOrderInvoicing::class);

    expect($class->getConstructor())->toBeNull()
        ->and($class->hasMethod('__invoke'))->toBeTrue()
        ->and($class->hasMethod('forOrders'))->toBeTrue()
        ->and($class->hasMethod('forInvoices'))->toBeTrue();
});

it('is referenced only by the orders list, the order detail and the billing screen', function () {
    expect(class_exists(DescribeOrderInvoicing::class))->toBeTrue();

    $users = array_values(array_diff(
        filesMentioning('DescribeOrderInvoicing', 'app', 'resources/views', 'routes', 'config', 'database'),
        ['app/Actions/Invoices/DescribeOrderInvoicing.php'],
    ));

    expect(array_diff($users, [
        'app/Livewire/Orders/Index.php',
        'app/Livewire/Orders/Show.php',
        'app/Livewire/Invoices/Index.php',
    ]))->toBe([]);
});

it('is not used by any action that enforces a rule', function () {
    expect(class_exists(DescribeOrderInvoicing::class))->toBeTrue()
        ->and(filesMentioning('DescribeOrderInvoicing', 'app/Actions'))->toBe(['app/Actions/Invoices/DescribeOrderInvoicing.php']);
});
