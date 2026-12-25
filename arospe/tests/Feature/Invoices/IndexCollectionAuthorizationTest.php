<?php

// Story 0110a (T-28, T-29) -- the abilities and the locked ids of the Billing collect and undo writers:
// absent buttons, silent openers, forged writes after losing invoices.collect, client-written ids.

use App\Livewire\Invoices\Index;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Invoicing;

beforeEach(function () {
    BillingList::prepare();
});

test('without invoices.collect no collect or undo button exists and the openers open nothing (T-28)', function () {
    $open = BillingList::uncollected();
    $collected = BillingList::collectedInvoice();
    BillingList::method();
    BillingList::actor(['invoices.view', 'invoices.send', 'orders.view']);

    $component = Livewire::test(Index::class);
    $html = $component->html();

    foreach ([$open, $collected] as $invoice) {
        expect(BillingList::has($html, 'collect-invoice-'.$invoice->id))->toBeFalse()
            ->and(BillingList::has($html, 'undo-invoice-'.$invoice->id))->toBeFalse();
    }

    $component->call('openCollectModal', $open->id)->assertSet('collectInvoiceId', null)->assertSet('showCollectModal', false)
        ->call('confirmUndoCollection', $collected->id)->assertSet('undoInvoiceId', null)->assertSet('showUndoDialog', false);
});

test('a forged collectInvoice after losing invoices.collect is refused with 403, logged on the collect ability and writes nothing (T-28)', function () {
    $invoice = BillingList::uncollected();
    $actor = BillingList::collector();
    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->assertSet('collectInvoiceId', $invoice->id);
    $before = Collecting::snapshot($invoice->order);

    $actor->revokePermissionTo('invoices.collect');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Log::spy();

    $component->call('collectInvoice')->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'collect')
        ->once();
    expect(Collecting::snapshot($invoice->order))->toBe($before);
});

test('a forged undoCollection after losing invoices.collect is refused with 403, logged on the uncollect ability and writes nothing (T-28)', function () {
    $invoice = BillingList::collectedInvoice();
    $actor = BillingList::collector();
    $component = Livewire::test(Index::class)->call('confirmUndoCollection', $invoice->id)->assertSet('undoInvoiceId', $invoice->id);
    $before = Collecting::snapshot($invoice->order);

    $actor->revokePermissionTo('invoices.collect');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Log::spy();

    $component->call('undoCollection')->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'uncollect'
            && ($context['target_type'] ?? null) === 'invoice')
        ->once();
    expect(Collecting::snapshot($invoice->order))->toBe($before)
        ->and($invoice->fresh()->isCollected())->toBeTrue();
});

test('the collect and undo ids cannot be set from the client (T-29)', function (string $property) {
    $invoice = BillingList::uncollected();
    BillingList::collector();

    expect(fn () => Livewire::test(Index::class)->set($property, $invoice->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['collectInvoiceId', 'undoInvoiceId']);

test('the collect and undo openers are no-ops for an unknown id, an id off the current page and a row the describer blocks (T-29)', function () {
    $blockedOrder = Collecting::order('1000.00', ['invoice_out_of_date_at' => now()]);
    $blockedOpen = Collecting::invoice($blockedOrder, '600.00', false, ['issued_at' => now()->addDay()]);
    $refundedOrder = Collecting::order('1000.00', ['refunded_amount' => '100.00']);
    $blockedCollected = Collecting::invoice($refundedOrder, '600.00', true, ['issued_at' => now()->addDay()]);
    $plain = BillingList::uncollected();
    $paged = Collecting::order('1000.00');

    for ($i = 0; $i < 26; $i++) {
        Collecting::invoice($paged, '10.00', false, ['issued_at' => now()->addDays(2)->addMinutes($i)]);
    }

    $offPageCollected = Collecting::invoice(Collecting::order('1000.00'), '600.00', true, ['issued_at' => '2020-01-01 00:00:00']);
    $offPageOpen = Collecting::invoice(Collecting::order('1000.00'), '600.00', false, ['issued_at' => '2020-01-01 00:00:00']);
    BillingList::collector();

    $component = Livewire::test(Index::class);

    foreach ([(string) Str::uuid(), $offPageOpen->id, $blockedOpen->id, $blockedCollected->id] as $id) {
        $component->call('openCollectModal', $id)->assertSet('collectInvoiceId', null)->assertSet('showCollectModal', false);
    }

    foreach ([(string) Str::uuid(), $offPageCollected->id, $blockedCollected->id, $plain->id] as $id) {
        $component->call('confirmUndoCollection', $id)->assertSet('undoInvoiceId', null)->assertSet('showUndoDialog', false);
    }
});

test('a writer with no locked id is a silent no-op and writes nothing (T-29)', function () {
    $open = BillingList::uncollected();
    $collected = BillingList::collectedInvoice();
    BillingList::collector();
    $before = [Collecting::snapshot($open->order), Collecting::snapshot($collected->order)];

    $component = Livewire::test(Index::class)->call('collectInvoice')->call('undoCollection')->call('closeCollectModal')->call('cancelUndo');

    $component->assertHasNoErrors()->assertSet('collectError', null);
    expect([Collecting::snapshot($open->order), Collecting::snapshot($collected->order)])->toBe($before);
});

test('a pending send cannot be redirected into a collect or an undo (T-29)', function () {
    $invoice = Delivering::invoice(Invoicing::thousandOrder());
    BillingList::method();
    BillingList::actor(['invoices.view', 'invoices.send', 'invoices.collect', 'orders.view']);

    $component = Livewire::test(Index::class)->call('confirmSendInvoice', $invoice->id)->assertSet('pendingInvoiceId', $invoice->id);
    $component->call('collectInvoice')->call('undoCollection')->assertSet('pendingInvoiceId', $invoice->id);

    expect($invoice->fresh()->isCollected())->toBeFalse()
        ->and(DB::table('orders')->where('id', $invoice->order_id)->value('collected_amount'))->toBe('0.00');
});

test('opening one collection dialog clears the other, so the undo dialog never names the invoice of a stale collect dialog (T-29)', function () {
    $open = BillingList::uncollected();
    $collected = BillingList::collectedInvoice();
    BillingList::method();
    BillingList::collector();

    Livewire::test(Index::class)
        ->call('openCollectModal', $open->id)->assertSet('collectInvoiceId', $open->id)
        ->call('confirmUndoCollection', $collected->id)
        ->assertSet('collectInvoiceId', null)->assertSet('showCollectModal', false)
        ->assertSet('undoInvoiceId', $collected->id)->assertSet('showUndoDialog', true)
        ->assertSet('dialogInvoiceNumber', $collected->number)
        ->call('openCollectModal', $open->id)
        ->assertSet('undoInvoiceId', null)->assertSet('showUndoDialog', false)
        ->assertSet('collectInvoiceId', $open->id)->assertSet('dialogInvoiceNumber', $open->number);
});
