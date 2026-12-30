<?php

// Story 0107 (T-34, FD-5) -- `invoice_lines.refund_id`: nullable char(36) after `order_item_id`, a restrict foreign key on
// `refunds.id`, a plain (non-unique) index, null on voiding lines, `down()` dropping the key before the column, and the
// `InvoiceLine::refund()` relation. MySQL DDL implicitly commits, so reversibility is a file-content check (repo precedent).

use App\Models\InvoiceLine;
use App\Models\Refund;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Correcting;

test('refund_id is a nullable char(36) column right after order_item_id', function () {
    $columns = collect(Schema::getColumns('invoice_lines'));
    $names = $columns->pluck('name')->all();
    $column = $columns->firstWhere('name', 'refund_id');

    expect($column)->not->toBeNull()
        ->and($column['type'])->toBe('char(36)')
        ->and($column['nullable'])->toBeTrue()
        ->and($names[array_search('refund_id', $names, true) - 1])->toBe('order_item_id');
});

test('refund_id restricts the delete of a refund and its index is not unique', function () {
    $key = collect(Schema::getForeignKeys('invoice_lines'))->first(fn (array $foreignKey): bool => $foreignKey['columns'] === ['refund_id']);
    $index = collect(Schema::getIndexes('invoice_lines'))->first(fn (array $index): bool => $index['columns'] === ['refund_id']);

    expect($key)->not->toBeNull()
        ->and($key['foreign_table'])->toBe('refunds')
        ->and(strtolower($key['on_delete']))->toBe('restrict')
        ->and($index)->not->toBeNull()
        ->and($index['unique'])->toBeFalse();
});

test('a refund settled on invoice lines cannot be deleted, and one refund row can sit on two lines', function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    Correcting::canceller();
    $order = Correcting::order();
    Correcting::invoice($order, '600.00', true);
    Correcting::invoice($order, '400.00', true);

    Correcting::refund($order, 5);

    $refund = Refund::query()->sole();
    $lines = InvoiceLine::query()->where('refund_id', $refund->id)->get();

    expect($lines)->toHaveCount(2)
        ->and($lines->first()->refund())->toBeInstanceOf(BelongsTo::class)
        ->and($lines->first()->refund->is($refund))->toBeTrue()
        ->and(fn () => DB::table('refunds')->where('id', $refund->id)->delete())->toThrow(QueryException::class, 'foreign key constraint fails');
});

test('voiding lines of a cancellation have no refund_id', function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Correcting::prepare();
    Correcting::canceller();
    $order = Correcting::order();
    Correcting::invoice($order, null);

    Correcting::cancel($order);

    $lines = Correcting::correctives($order)->sole()->lines;

    expect($lines)->not->toBeEmpty()
        ->and($lines->every(fn (InvoiceLine $line): bool => $line->refund_id === null))->toBeTrue();
});

test('down() drops the foreign key before the column', function () {
    $files = glob(database_path('migrations/*_add_refund_id_to_invoice_lines_table.php'));

    expect($files)->toHaveCount(1);

    $source = (string) file_get_contents($files[0]);
    $down = substr($source, (int) strpos($source, 'function down'));

    expect($source)->toContain('restrictOnDelete')
        ->and(strpos($down, 'dropForeign'))->toBeInt()
        ->and(strpos($down, 'dropForeign'))->toBeLessThan((int) strpos($down, 'dropColumn'));
});
