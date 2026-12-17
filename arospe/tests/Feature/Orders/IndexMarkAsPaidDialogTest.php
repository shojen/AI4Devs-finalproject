<?php

// Story 0106a (T-9d, FD-13) -- the orders list's "Mark as paid" confirm dialog: the same change as the detail one. The
// server-built row gains `debt` (two-decimal string) and `needsInvoice` (bool), computed from the page query and the
// invoice-total aggregate, so opening the dialog adds no per-row or per-dialog query.

use App\Livewire\Orders\Index;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

function indexDialogActor(string $locale = 'en'): User
{
    $actor = MarkAsPaidUi::actor(['orders.view', 'orders.edit', 'invoices.collect', 'invoices.create'], $locale);
    test()->actingAs($actor);

    return $actor;
}

function indexDialogPartlyCollected(): Order
{
    $order = Invoicing::thousandOrder(['order_number' => 'ORD-IDX-400']);
    Collecting::invoice($order, '600.00', true);
    Collecting::sync($order);

    return $order->fresh();
}

function indexDialogOpen(Order $order): string
{
    return MarkAsPaidUi::dialog(Livewire::test(Index::class)->call('confirmMarkAsPaid', $order->id)->html());
}

// T-9d
test('situation 2 with 600.00 collected shows 400.00 under the amount-due label, the issue notice and the collect body (T-9d)', function () {
    indexDialogActor();
    $order = indexDialogPartlyCollected();

    $dialog = indexDialogOpen($order);

    expect($dialog)->toContain(e(__('orders.payment.dialog_amount_due')))
        ->toContain('€ 400.00')
        ->toContain(e(__('orders.payment.dialog_issue_notice')))
        ->toContain(e(__('orders.payment.dialog_body_collect', ['number' => 'ORD-IDX-400'])))
        ->not->toContain('Amount received')
        ->not->toContain('1000.00')
        ->not->toContain('1,000.00');
});

test('a fully invoiced order with 400.00 uncollected shows that debt and no issue notice (T-9d)', function (int $situation) {
    indexDialogActor();
    $order = Shortcut::situation($situation);

    $dialog = indexDialogOpen($order);

    expect($dialog)->toContain('€ 400.00')
        ->toContain(e(__('orders.payment.dialog_body_collect', ['number' => $order->order_number])))
        ->not->toContain(e(__('orders.payment.dialog_issue_notice')));
})->with([4]);

test('the amount shown is debt(), never the total, for a pending order with refunds recorded (T-9d)', function () {
    indexDialogActor();
    $order = Shortcut::situation(10);

    expect(indexDialogOpen($order))->toContain('€ 900.00')->not->toContain('1000.00');
});

test('the row\'s debt and needsInvoice equal the model\'s debt() and needsInvoiceToMarkAsPaid() for every offered situation (T-9d)', function (int $situation) {
    indexDialogActor();
    $order = Shortcut::situation($situation);

    $row = collect(Livewire::test(Index::class)->instance()->orders)->firstWhere('id', $order->id);
    $reloaded = Order::query()->withSum('invoices', 'total')->findOrFail($order->id);

    expect($row['debt'])->toBe($reloaded->debt())
        ->and($row['needsInvoice'])->toBe($reloaded->needsInvoiceToMarkAsPaid());
})->with([1, 2, 3, 4, 10]);

test('opening the dialog adds no query beyond the memoised page query: no per-row, no per-dialog query on invoices (T-9d)', function () {
    indexDialogActor();
    foreach ([1, 2, 3, 4] as $situation) {
        Shortcut::situation($situation);
    }
    $order = Shortcut::situation(3);
    $component = Livewire::test(Index::class);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $component->call('confirmMarkAsPaid', $order->id);

    $standalone = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'invoices') && ! str_contains($sql, 'from `orders`'));
    $orderQueries = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from `orders`'));

    // Story 0109a: the page's one batch invoice read (DescribeOrderInvoicing::forOrders, FD-8) is a
    // page-level `where order_id in (...)` query, never a per-row or per-dialog one.
    expect($orderQueries)->toHaveCount(1)
        ->and($standalone)->toHaveCount(1)
        ->and(array_values($standalone)[0])->toMatch('/`order_id` in \\(/');
});

test('the per-page query count is the same for 1 order as for 12 mixed situations (T-9d, T-26)', function () {
    indexDialogActor();
    Shortcut::situation(3);
    Livewire::test(Index::class);

    $count = function (): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        Livewire::test(Index::class);

        return $queries;
    };

    $one = $count();
    foreach ([1, 2, 4, 5, 6, 7, 8, 9, 10] as $situation) {
        Shortcut::situation($situation);
    }

    expect($count())->toBe($one);
});

test('a Spanish administrator gets the list dialog in Spanish, amount due and issue notice included (T-9d)', function () {
    $actor = indexDialogActor('es');
    app()->setLocale($actor->ui_locale);
    $order = indexDialogPartlyCollected();

    $dialog = indexDialogOpen($order);

    expect($dialog)->toContain('Importe pendiente')
        ->toContain('Esto marca como cobradas por transferencia bancaria todas las facturas pendientes de cobro del pedido ORD-IDX-400. No se puede deshacer desde aquí.')
        ->toContain('Primero se emitirá una factura por el importe aún no facturado.')
        ->not->toContain('Importe recibido');
});

test('the serialized snapshot carries neither the debt nor the notice of the confirmed row (FD-13)', function () {
    indexDialogActor();
    $order = indexDialogPartlyCollected();

    $snapshot = json_encode(Livewire::test(Index::class)->call('confirmMarkAsPaid', $order->id)->getData());

    expect($snapshot)->toContain($order->id)
        ->not->toContain('400.00')
        ->not->toContain('needsInvoice');
});
