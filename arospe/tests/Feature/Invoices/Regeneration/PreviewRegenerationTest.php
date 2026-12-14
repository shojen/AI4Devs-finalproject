<?php

// Story 0108 (T-9b, FD-5, FD-6) -- the preview and the action share PlanRegeneration, so the dialog can never show other arithmetic than
// the action performs. The preview is read-only and needs invoices.view; the plan is pure.

use App\Actions\Invoices\PlanRegeneration;
use App\Actions\Invoices\PreviewRegeneration;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Invoices\Regenerating;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    expect(class_exists(PreviewRegeneration::class))->toBeTrue();
});

/**
 * The scenarios the plan is checked against: [invoices as [amount, collected], new goods, expected plan figures].
 */
dataset('regeneration_plans', [
    'worked example' => [[['600.00', true], ['400.00', false]], '800.00', ['liveInvoiceCount' => 2, 'voidedTotal' => '1000.00', 'collected' => '600.00', 'billable' => '800.00', 'newCollectedAmount' => '600.00', 'newUncollectedAmount' => '200.00', 'requiresCollect' => true]],
    'nothing collected' => [[['600.00', false], ['400.00', false]], '800.00', ['liveInvoiceCount' => 2, 'voidedTotal' => '1000.00', 'collected' => '0.00', 'billable' => '800.00', 'newCollectedAmount' => '0.00', 'newUncollectedAmount' => '800.00', 'requiresCollect' => false]],
    'billable equals collected' => [[['600.00', true], ['400.00', false]], '600.00', ['liveInvoiceCount' => 2, 'voidedTotal' => '1000.00', 'collected' => '600.00', 'billable' => '600.00', 'newCollectedAmount' => '600.00', 'newUncollectedAmount' => '0.00', 'requiresCollect' => true]],
    'raised total' => [[['600.00', true], ['400.00', false]], '1200.00', ['liveInvoiceCount' => 2, 'voidedTotal' => '1000.00', 'collected' => '600.00', 'billable' => '1200.00', 'newCollectedAmount' => '600.00', 'newUncollectedAmount' => '600.00', 'requiresCollect' => true]],
    'zero billable' => [[['600.00', false]], '0.00', ['liveInvoiceCount' => 1, 'voidedTotal' => '600.00', 'collected' => '0.00', 'billable' => '0.00', 'newCollectedAmount' => '0.00', 'newUncollectedAmount' => '0.00', 'requiresCollect' => false]],
]);

/**
 * @param  list<array{0: string, 1: bool}>  $invoices
 */
function planFixture(array $invoices, string $goods): Order
{
    $order = Correcting::order();

    foreach ($invoices as [$amount, $collected]) {
        Correcting::invoice($order, $amount, $collected);
    }

    return Regenerating::edit($order, $goods);
}

test('the plan computes the figures of the dialog and blocks nothing on an out-of-date order (T-9b, FD-5)', function (array $invoices, string $goods, array $expected) {
    $order = planFixture($invoices, $goods);

    $plan = app(PlanRegeneration::class)($order);

    expect($plan)->toMatchArray($expected + ['blockedReasonKey' => null]);
})->with('regeneration_plans');

test('the preview returns exactly the plan and the action then performs exactly it (T-9b, FD-5)', function (array $invoices, string $goods, array $expected) {
    $order = planFixture($invoices, $goods);
    Regenerating::regenerator('invoices.view', 'invoices.create', 'invoices.collect');

    $preview = app(PreviewRegeneration::class)($order);

    expect($preview)->toBe(app(PlanRegeneration::class)($order))
        ->and($preview)->toMatchArray($expected);

    Regenerating::run($order);

    $new = Regenerating::standards($order)->filter(fn (Invoice $invoice): bool => $invoice->voided_at === null)->values();
    $correctives = Correcting::correctives($order);

    expect($correctives)->toHaveCount($preview['liveInvoiceCount'])
        ->and(bcmul(Invoicing::sum($correctives, 'total'), '-1', 2))->toBe($preview['voidedTotal'])
        ->and(Invoicing::sum($new->filter(fn (Invoice $invoice): bool => $invoice->isCollected()), 'total'))->toBe($preview['newCollectedAmount'])
        ->and(Invoicing::sum($new->reject(fn (Invoice $invoice): bool => $invoice->isCollected()), 'total'))->toBe($preview['newUncollectedAmount'])
        ->and(Correcting::figures($order)['collected'])->toBe($preview['collected']);
})->with('regeneration_plans');

test('the plan names a blocked reason when the order is not out of date, when collected exceeds billable and when the issuer is incomplete (FD-5)', function () {
    $current = planFixture([['600.00', false]], '800.00');
    $current->forceFill(['invoice_out_of_date_at' => null])->save();

    expect(app(PlanRegeneration::class)($current->fresh())['blockedReasonKey'])->toBe('invoices.errors.not_out_of_date');

    $corrupt = planFixture([['600.00', true]], '800.00');
    $corrupt->forceFill(['total' => '500.00', 'subtotal' => '500.00'])->save();

    expect(app(PlanRegeneration::class)($corrupt->fresh())['blockedReasonKey'])->toBe('invoices.errors.collected_exceeds_billable');

    $issuer = planFixture([['600.00', false]], '800.00');
    InvoiceSetting::query()->firstOrFail()->forceFill(['issuer_legal_name' => ''])->save();

    expect(app(PlanRegeneration::class)($issuer->fresh())['blockedReasonKey'])->toBe('invoices.errors.issuer_incomplete');
});

test('the preview writes nothing: no row, no number, no lock on the numbering tables (T-9b)', function () {
    $order = planFixture([['600.00', true], ['400.00', false]], '800.00');
    Regenerating::regenerator('invoices.view');
    $before = Collecting::snapshot($order);
    $counters = Numbering::snapshot();

    $statements = Correcting::statements(fn () => app(PreviewRegeneration::class)($order));

    expect(Collecting::snapshot($order))->toBe($before)
        ->and(Numbering::snapshot())->toBe($counters)
        ->and(collect($statements)->filter(fn (string $sql): bool => str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete') || str_contains($sql, 'for update') || str_contains($sql, 'for share'))->all())->toBe([]);
});

test('the preview needs invoices.view: other callers are refused and logged (T-9b, FD-6)', function (array $permissions) {
    $order = planFixture([['600.00', true]], '800.00');
    $actor = User::factory()->create();

    if ($permissions !== []) {
        $actor->givePermissionTo($permissions);
    }

    $this->actingAs($actor);
    Log::spy();

    expect(fn () => app(PreviewRegeneration::class)($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'view')
        ->once();
})->with([
    'no permission' => [[]],
    'invoices.create' => [['invoices.create']],
    'invoices.collect' => [['invoices.collect']],
    'orders.edit' => [['orders.edit']],
]);

test('the plan is pure: it does not authorize and reads nothing it does not need, and the action and the preview both depend on it (FD-5)', function () {
    $previewSource = file_get_contents(app_path('Actions/Invoices/PreviewRegeneration.php'));
    $actionSource = file_get_contents(app_path('Actions/Invoices/RegenerateOrderInvoices.php'));
    $planSource = file_get_contents(app_path('Actions/Invoices/PlanRegeneration.php'));

    expect($previewSource)->toContain('PlanRegeneration')
        ->and($actionSource)->toContain('PlanRegeneration')
        ->and($planSource)->not->toContain('Gate')
        ->and($planSource)->not->toContain('forceFill')
        ->and($planSource)->not->toContain('lockForUpdate');
});
