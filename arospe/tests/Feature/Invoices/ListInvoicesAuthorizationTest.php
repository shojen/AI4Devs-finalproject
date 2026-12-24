<?php

// Story 0110 (R-2) -- ListInvoices authorizes `viewAny` on Invoice first, and a refusal is logged.

use App\Actions\Invoices\ListInvoices;
use App\Models\Invoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Invoices\BillingList;

beforeEach(function () {
    BillingList::prepare();
});

test('a caller without invoices.view is refused before any invoice is read, whatever else they hold', function (array $permissions) {
    BillingList::standard();
    BillingList::actor($permissions);
    $touched = [];

    DB::listen(function ($query) use (&$touched): void {
        if (preg_match('/\b(invoices|invoice_lines|invoice_deliveries|orders|customers)\b/i', $query->sql) === 1) {
            $touched[] = $query->sql;
        }
    });

    expect(fn () => app(ListInvoices::class)())->toThrow(AuthorizationException::class)
        ->and($touched)->toBe([]);
})->with([
    'nothing' => [[]],
    'orders.view only' => [['orders.view']],
    'send only' => [['invoices.send']],
    'collect and create' => [['invoices.collect', 'invoices.create']],
    'settings view' => [['invoice-settings.view']],
]);

test('a refusal writes one warning naming the viewAny ability on invoice and no invoice data', function () {
    $invoice = Invoice::factory()->create(['recipient_name' => 'Secret Recipient']);
    $actor = BillingList::actor(['orders.view']);
    Log::spy();

    try {
        app(ListInvoices::class)(['search' => 'Secret']);
    } catch (AuthorizationException) {
        //
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'viewAny'
            && ($context['target_type'] ?? null) === 'invoice'
            && ! str_contains((string) json_encode($context), 'Secret Recipient')
            && ! str_contains((string) json_encode($context), $invoice->number))
        ->once();
});

test('an unauthenticated caller is refused and logged without an actor id', function () {
    Log::spy();

    expect(fn () => app(ListInvoices::class)())->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => ($context['actor_id'] ?? null) === null
            && ($context['ability'] ?? null) === 'viewAny'
            && ($context['target_type'] ?? null) === 'invoice')
        ->once();
});

test('invoices.view alone is enough and logs nothing', function () {
    $invoice = BillingList::standard();
    BillingList::actor(['invoices.view']);
    Log::spy();

    $rows = app(ListInvoices::class)()->items();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($invoice->id);
    Log::shouldNotHaveReceived('warning');
});
