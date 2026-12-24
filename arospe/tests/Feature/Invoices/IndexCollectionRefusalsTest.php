<?php

// Story 0110a (T-25, T-26, T-30) -- refusals of collect (shown inside the open dialog) and of undo (the
// dialog closes and a danger toast carries the message), each arranged after the dialog opened.

use App\Actions\Invoices\CollectInvoice;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Livewire\Invoices\Index;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\InvoicesPanel;

beforeEach(function () {
    BillingList::prepare();
});

test('a collect refusal after the dialog opened is shown inside it, the dialog stays open and nothing is written (T-25)', function (Closure $change, string $messageKey) {
    $invoice = BillingList::uncollected();
    BillingList::collector();
    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->assertSet('showCollectModal', true);

    $change($invoice);
    $before = Collecting::snapshot($invoice->order);

    $component->call('collectInvoice');

    $component->assertSet('collectError', __($messageKey))
        ->assertSet('showCollectModal', true)
        ->assertSet('collectInvoiceId', $invoice->id);

    expect(BillingList::has($component->html(), 'collect-error'))->toBeTrue()
        ->and($component->html())->toContain(e(__($messageKey)))
        ->and(InvoicesPanel::toast($component, 'success'))->toBeNull()
        ->and(Collecting::snapshot($invoice->order))->toBe($before)
        ->and($component->instance()->rowStates[$invoice->id]['canCollect'])->toBeFalse();
})->with([
    'voided' => [fn (Invoice $invoice) => DB::table('invoices')->where('id', $invoice->id)->update(['voided_at' => now()]), 'invoices.errors.collect_voided'],
    'already collected' => [fn (Invoice $invoice) => app(CollectInvoice::class)($invoice->fresh(), Collecting::method(), OrderPaymentType::Paypal), 'invoices.errors.already_collected'],
    'cancelled order' => [fn (Invoice $invoice) => DB::table('orders')->where('id', $invoice->order_id)->update(['status' => OrderStatus::Cancelled->value]), 'invoices.errors.collection_cancelled'],
    'out of date' => [fn (Invoice $invoice) => DB::table('orders')->where('id', $invoice->order_id)->update(['invoice_out_of_date_at' => now()]), 'invoices.errors.out_of_date'],
]);

test('two managers: the invoice collected by the first is refused to the second inside the dialog and the row shows it collected (T-30)', function () {
    $invoice = BillingList::uncollected();
    BillingList::collector();
    $second = Livewire::test(Index::class)->call('openCollectModal', $invoice->id);

    $first = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->call('collectInvoice');
    expect($invoice->fresh()->isCollected())->toBeTrue();
    $collectedBy = $invoice->fresh()->collection_type;

    $second->call('collectInvoice');

    $second->assertSet('collectError', __('invoices.errors.already_collected'))->assertSet('showCollectModal', true);
    $row = BillingList::row($second->html(), $invoice->id);

    expect($row)->toContain(e(__('invoices.badges.collected')))
        ->and($row)->not->toContain(e(__('invoices.badges.not_collected')))
        ->and($invoice->fresh()->collection_type)->toBe($collectedBy)
        ->and(InvoicesPanel::toast($first, 'success'))->not->toBeNull();
});

test('confirming the undo opens the dialog with its hooks and undoing reverses the collection, toasts and refreshes the row (T-26)', function () {
    $invoice = BillingList::collectedInvoice();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('confirmUndoCollection', $invoice->id);

    $component->assertSet('undoInvoiceId', $invoice->id)->assertSet('showUndoDialog', true);
    expect($component->html())->toContain('data-test="confirm-dialog-undo-collection"')
        ->toContain('data-test="confirm-dialog-undo-collection-confirm"')
        ->toContain('data-test="confirm-dialog-undo-collection-dismiss"')
        ->toContain(e(__('invoices.undo.title', ['number' => $invoice->number])));

    $component->call('undoCollection');

    expect($invoice->fresh()->isCollected())->toBeFalse()
        ->and($invoice->order->fresh()->debt())->toBe('1000.00')
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('invoices.undo.done'))
        ->and(BillingList::row($component->html(), $invoice->id))->toContain(e(__('invoices.badges.not_collected')));
    $component->assertSet('showUndoDialog', false)->assertSet('undoInvoiceId', null);
});

test('cancelling the undo closes the dialog and keeps the collection (T-26)', function () {
    $invoice = BillingList::collectedInvoice();
    BillingList::collector();

    Livewire::test(Index::class)->call('confirmUndoCollection', $invoice->id)->call('cancelUndo')
        ->assertSet('showUndoDialog', false)->assertSet('undoInvoiceId', null);

    expect($invoice->fresh()->isCollected())->toBeTrue();
});

test('an undo refusal after the dialog opened closes it, toasts the action message in danger and changes nothing (T-26)', function (Closure $change, string $messageKey) {
    $invoice = BillingList::collectedInvoice();
    BillingList::collector();
    $component = Livewire::test(Index::class)->call('confirmUndoCollection', $invoice->id)->assertSet('showUndoDialog', true);

    $change($invoice);
    $before = Collecting::snapshot($invoice->order);

    $component->call('undoCollection');

    $component->assertSet('showUndoDialog', false)->assertSet('undoInvoiceId', null);

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__($messageKey))
        ->and(InvoicesPanel::toast($component, 'success'))->toBeNull()
        ->and(Collecting::snapshot($invoice->order))->toBe($before)
        ->and($component->instance()->rowStates[$invoice->id]['canUndo'])->toBeFalse();
})->with([
    'not collected' => [fn (Invoice $invoice) => DB::table('invoices')->where('id', $invoice->id)->update(['collected_at' => null]), 'invoices.errors.not_collected'],
    'voided' => [fn (Invoice $invoice) => DB::table('invoices')->where('id', $invoice->id)->update(['voided_at' => now()]), 'invoices.errors.collect_voided'],
    'has a corrective' => [fn (Invoice $invoice) => Collecting::corrective($invoice, '-100.00'), 'invoices.errors.undo_has_corrective'],
    'order has a refund' => [fn (Invoice $invoice) => DB::table('orders')->where('id', $invoice->order_id)->update(['refunded_amount' => '100.00']), 'invoices.errors.undo_has_refund'],
    'cancelled order' => [fn (Invoice $invoice) => DB::table('orders')->where('id', $invoice->order_id)->update(['status' => OrderStatus::Cancelled->value]), 'invoices.errors.collection_cancelled'],
    'out of date' => [fn (Invoice $invoice) => DB::table('orders')->where('id', $invoice->order_id)->update(['invoice_out_of_date_at' => now()]), 'invoices.errors.out_of_date'],
]);
