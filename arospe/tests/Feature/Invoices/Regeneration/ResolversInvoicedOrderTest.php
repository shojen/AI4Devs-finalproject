<?php

// Story 0108 (T-10, T-23b; FD-1, FD-3, Q-0108-5) -- the two system resolvers lock the order, recompute from the locked row and call
// the shared hook: they set the out-of-date mark only when tax or total really changed, and when a resolution would leave the billable
// below what was collected they write nothing new, flag the order `tax_total_below_collected` and never throw.

use App\Actions\Orders\ResolveOrderTaxRegion;
use App\Actions\Orders\ResolveVirtualOrderSalesRegion;
use App\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\SalesRegion;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    SalesRegion::factory()->isDefault()->withRate('21.000')->create();
});

/**
 * An unresolved order of 500.00 of goods taxed at 21 % (total 605.00), with one 600.00 invoice, collected or not.
 *
 * @param  'physical'|'virtual'  $kind
 * @param  array<string, mixed>  $overrides
 */
function unresolvedInvoicedOrder(string $kind, bool $collected, array $overrides = []): Order
{
    $order = Correcting::order([['Mug', 'MUG-1', 5, '100.00']], '21.000', '0.00', array_replace([
        'sales_region_id' => null,
        'shipping_country' => 'FR',
        'billing_country' => 'FR',
        'ip_derived_country' => 'FR',
    ], $overrides));

    if ($kind === 'virtual') {
        Correcting::line($order)->product->forceFill(['type' => ProductType::Virtual])->save();
    }

    Correcting::invoice($order, '600.00', $collected);

    return $order->fresh();
}

function resolveWith(string $kind, Order $order): void
{
    $kind === 'physical'
        ? app(ResolveOrderTaxRegion::class)($order->fresh())
        : app(ResolveVirtualOrderSalesRegion::class)($order->fresh());
}

test('a resolution that changes the tax or the total of an invoiced order marks it out of date (T-10)', function (string $kind) {
    SalesRegion::factory()->withRate('10.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, false);

    resolveWith($kind, $order);

    $fresh = $order->fresh();

    expect($fresh->total)->toBe('550.00')
        ->and($fresh->invoice_out_of_date_at)->not->toBeNull();
})->with(['physical', 'virtual']);

test('a resolution that changes neither tax nor total does not mark the order (T-10)', function (string $kind) {
    SalesRegion::factory()->withRate('21.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, false);

    resolveWith($kind, $order);

    $fresh = $order->fresh();

    expect($fresh->sales_region_id)->not->toBeNull()
        ->and($fresh->total)->toBe('605.00')
        ->and($fresh->invoice_out_of_date_at)->toBeNull();
})->with(['physical', 'virtual']);

test('an order without a live invoice, or a cancelled one, is resolved without a mark (T-10)', function (string $state) {
    SalesRegion::factory()->withRate('10.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder('physical', false);

    if ($state === 'no live invoice') {
        Invoice::query()->where('order_id', $order->id)->toBase()->update(['voided_at' => now()]);
    } else {
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
    }

    resolveWith('physical', $order);

    expect($order->fresh()->total)->toBe('550.00')
        ->and($order->fresh()->invoice_out_of_date_at)->toBeNull();
})->with(['no live invoice', 'cancelled']);

test('a resolution that would leave the billable below the collected amount leaves the totals unchanged, flags the order and never throws (T-23b, Q-0108-5)', function (string $kind) {
    SalesRegion::factory()->withRate('0.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, true);
    $before = Collecting::snapshot($order);

    resolveWith($kind, $order);

    $fresh = $order->fresh();

    expect($fresh->total)->toBe('605.00')
        ->and($fresh->tax_amount)->toBe('105.00')
        ->and($fresh->sales_region_id)->toBeNull()
        ->and((string) $fresh->tax_rate)->toBe('21.000')
        ->and($fresh->flagged_for_review)->toBeTrue()
        ->and($fresh->flag_reason)->toBe('tax_total_below_collected')
        ->and($fresh->invoice_out_of_date_at)->toBeNull()
        ->and(Collecting::snapshot($order)['invoices'])->toBe($before['invoices'])
        ->and(bccomp($fresh->billableAmount(), (string) $fresh->collected_amount, 2))->toBeGreaterThanOrEqual(0);
})->with(['physical', 'virtual']);

test('a resolution below the collected amount keeps a flag reason already recorded (S-1)', function (string $kind) {
    SalesRegion::factory()->withRate('0.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, true, ['flagged_for_review' => true, 'flag_reason' => 'country_mismatch']);

    resolveWith($kind, $order);

    $fresh = $order->fresh();

    expect($fresh->flagged_for_review)->toBeTrue()
        ->and($fresh->flag_reason)->toBe('country_mismatch')
        ->and($fresh->total)->toBe('605.00');
})->with(['physical', 'virtual']);

test('the same resolution is applied when what is collected stays covered, and an uncollected order is never flagged by the check (T-23b)', function (string $kind) {
    SalesRegion::factory()->withRate('0.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, false);

    resolveWith($kind, $order);

    $fresh = $order->fresh();

    expect($fresh->total)->toBe('500.00')
        ->and($fresh->flagged_for_review)->toBeFalse()
        ->and($fresh->invoice_out_of_date_at)->not->toBeNull();
})->with(['physical', 'virtual']);

test('the label of the new flag reason exists in both locales (T-23b)', function (string $locale) {
    app()->setLocale($locale);

    expect(__('orders.flag_reasons.tax_total_below_collected'))->not->toBe('orders.flag_reasons.tax_total_below_collected');
})->with(['en', 'es']);

test('the resolvers recompute from the locked row, not from the instance they were handed (FD-3)', function (string $kind) {
    SalesRegion::factory()->withRate('10.000')->create(['slug' => 'fr']);
    $order = unresolvedInvoicedOrder($kind, false);
    $stale = $order->fresh();
    DB::table('orders')->where('id', $order->id)->update(['subtotal' => '300.00', 'total' => '363.00', 'tax_amount' => '63.00']);

    $kind === 'physical'
        ? app(ResolveOrderTaxRegion::class)($stale)
        : app(ResolveVirtualOrderSalesRegion::class)($stale);

    expect($order->fresh()->subtotal)->toBe('300.00')
        ->and($order->fresh()->total)->toBe('330.00');
})->with(['physical', 'virtual']);
