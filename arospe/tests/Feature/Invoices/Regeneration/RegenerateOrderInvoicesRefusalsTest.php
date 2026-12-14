<?php

// Story 0108 (T-24, T-26, T-27; FD-7) -- regeneration refuses, atomically and before consuming a number, when the order is not out of
// date, when the collected amount exceeds the billable (corrupted data) and when the current issuer data is incomplete.

use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    $this->actor = Regenerating::regenerator();
    expect(class_exists(RegenerateOrderInvoices::class))->toBeTrue();
});

/**
 * Run regeneration and return its validation errors; assert nothing at all changed.
 *
 * @return array<string, list<string>>
 */
function regenerationRefusal(Order $order): array
{
    $world = Correcting::world();

    $errors = Collecting::errors(fn () => Regenerating::run($order));

    expect(Correcting::world())->toBe($world);

    return $errors;
}

test('an order that is not out of date is refused with not_out_of_date and nothing is consumed (T-24)', function (string $state) {
    $order = Correcting::order();
    $first = Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');

    match ($state) {
        'never edited' => null,
        'already regenerated' => (function () use ($order): void {
            Regenerating::edit($order, '800.00');
            Regenerating::run($order);
        })(),
        'no live invoice' => (function () use ($order): void {
            Invoice::query()->where('order_id', $order->id)->toBase()->update(['voided_at' => now()]);
            Regenerating::edit($order, '800.00');
        })(),
        'cancelled' => $order->forceFill(['status' => OrderStatus::Cancelled, 'invoice_out_of_date_at' => now()])->save(),
    };

    $errors = regenerationRefusal($order);

    expect($errors)->not->toBe([])
        ->and(array_merge(...array_values($errors)))->toContain(__('invoices.errors.not_out_of_date'))
        ->and($first->fresh()->id)->toBe($first->id);
})->with(['never edited', 'already regenerated', 'no live invoice', 'cancelled']);

test('a collected amount above the billable (corrupted data) is refused with the raise-the-total message and nothing changes (T-26)', function () {
    [$order] = Regenerating::workedExample();
    $order->forceFill(['total' => '500.00', 'subtotal' => '500.00'])->save();

    $errors = regenerationRefusal($order);

    expect(array_merge(...array_values($errors)))->toContain(__('invoices.errors.collected_exceeds_billable'));
});

test('incomplete current issuer data is refused atomically, the mark is kept and no number is consumed (T-27)', function () {
    [$order] = Regenerating::workedExample();
    InvoiceSetting::query()->firstOrFail()->forceFill(['issuer_legal_name' => ''])->save();
    $counters = Numbering::snapshot();

    $errors = regenerationRefusal($order);

    expect(array_merge(...array_values($errors)))->toContain(__('invoices.errors.issuer_incomplete'))
        ->and(Numbering::snapshot())->toBe($counters)
        ->and($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
});

test('the refusal messages exist in both locales (T-24, T-26)', function (string $locale) {
    app()->setLocale($locale);

    expect(__('invoices.errors.not_out_of_date'))->not->toBe('invoices.errors.not_out_of_date')
        ->and(__('invoices.errors.collected_exceeds_billable'))->not->toBe('invoices.errors.collected_exceeds_billable');
})->with(['en', 'es']);
