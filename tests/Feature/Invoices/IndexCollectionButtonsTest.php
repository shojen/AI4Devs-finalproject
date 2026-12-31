<?php

// Story 0110a (T-31, T-33) -- which row offers Collect and Undo (FD-7), when they are disabled and why,
// and the reused lang keys (no new key is added).

use App\Livewire\Invoices\Index;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    BillingList::prepare();
});

test('Collect shows only on an uncollected live row and Undo only on a collected live row, both enabled (T-31)', function () {
    $open = BillingList::uncollected();
    $collected = BillingList::collectedInvoice();
    BillingList::collector();

    $html = Livewire::test(Index::class)->html();
    $openRow = BillingList::row($html, $open->id);
    $collectedRow = BillingList::row($html, $collected->id);

    expect(OrdersUi::enabled($openRow, 'collect-invoice-'.$open->id))->toBeTrue()
        ->and(BillingList::has($openRow, 'undo-invoice-'.$open->id))->toBeFalse()
        ->and(OrdersUi::enabled($collectedRow, 'undo-invoice-'.$collected->id))->toBeTrue()
        ->and(BillingList::has($collectedRow, 'collect-invoice-'.$collected->id))->toBeFalse()
        ->and($openRow)->toContain(e(__('invoices.panel.collect')))
        ->and($collectedRow)->toContain(e(__('invoices.panel.undo')));
});

test('no row offers Collect or Undo for a corrective or a voided invoice (T-31)', function () {
    $original = BillingList::collectedInvoice();
    $corrective = Collecting::corrective($original, '-100.00');
    $voidedOpen = Collecting::invoice(Collecting::order(), '600.00', false, ['voided_at' => now()]);
    $voidedCollected = Collecting::invoice(Collecting::order(), '600.00', true, ['voided_at' => now()]);
    BillingList::collector();

    $html = Livewire::test(Index::class)->html();

    foreach ([$corrective, $voidedOpen, $voidedCollected] as $invoice) {
        $row = BillingList::row($html, $invoice->id);

        expect($row)->not->toBe('')
            ->and(BillingList::has($row, 'collect-invoice-'.$invoice->id))->toBeFalse()
            ->and(BillingList::has($row, 'undo-invoice-'.$invoice->id))->toBeFalse();
    }
});

test('a blocked Collect or Undo is disabled with the describer reason as tooltip (T-31)', function () {
    $open = Collecting::invoice(Collecting::order('1000.00', ['invoice_out_of_date_at' => now()]), '600.00');
    $collected = Collecting::invoice(Collecting::order('1000.00', ['invoice_out_of_date_at' => now()]), '600.00', true);
    BillingList::collector();

    $component = Livewire::test(Index::class);
    $html = $component->html();
    $states = $component->instance()->rowStates;

    expect($states[$open->id]['canCollect'])->toBeFalse()
        ->and($states[$open->id]['collectReasonKey'])->not->toBeNull()
        ->and(OrdersUi::disabled($html, 'collect-invoice-'.$open->id))->toBeTrue()
        ->and(BillingList::row($html, $open->id))->toContain(e(__($states[$open->id]['collectReasonKey'])))
        ->and($states[$collected->id]['canUndo'])->toBeFalse()
        ->and($states[$collected->id]['undoReasonKey'])->not->toBeNull()
        ->and(OrdersUi::disabled($html, 'undo-invoice-'.$collected->id))->toBeTrue()
        ->and(BillingList::row($html, $collected->id))->toContain(e(__($states[$collected->id]['undoReasonKey'])));
});

test('the reused lang keys resolve in English and Spanish and the Billing view uses them (T-33)', function (string $key) {
    foreach (['en', 'es'] as $locale) {
        $text = __($key, [], $locale);

        expect($text)->toBeString()->not->toBe($key)->not->toBeEmpty();
    }

    expect(file_get_contents(resource_path('views/livewire/invoices.blade.php')))->toContain($key);
})->with(['invoices.panel.collect', 'invoices.panel.undo']);

test('the collect and undo toast keys exist in both languages with the same placeholders and the component uses them (T-33)', function (string $key) {
    $placeholders = fn (string $text): array => collect(preg_match_all('/:[a-z]+/', $text, $m) ? $m[0] : [])->sort()->values()->all();

    expect(__($key, [], 'en'))->not->toBe($key)
        ->and(__($key, [], 'es'))->not->toBe($key)
        ->and($placeholders(__($key, [], 'es')))->toBe($placeholders(__($key, [], 'en')))
        ->and(file_get_contents(app_path('Livewire/Invoices/Index.php')))->toContain("'".$key."'");
})->with(['invoices.collect.done', 'invoices.undo.done']);
