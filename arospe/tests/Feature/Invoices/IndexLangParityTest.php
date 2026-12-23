<?php

// Story 0110 (T-24) -- the new keys exist in lang/en and lang/es, key for key, with the same
// placeholders, and the rendered page prints no raw key. Phase 3 red step: none of them exists yet.

use App\Livewire\Invoices\Index;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Orders\MarkAsPaidUi;

/**
 * The new `invoices.index.*` keys of the story.
 *
 * @return list<string>
 */
function billingIndexKeys(): array
{
    return array_merge(
        ['title', 'summary', 'no_results', 'send.sent_original', 'send.sent_copy'],
        array_map(fn (string $column): string => 'columns.'.$column, ['number', 'type', 'order', 'customer', 'state', 'collected', 'delivery', 'actions']),
        array_map(fn (string $filter): string => 'filters.'.$filter, ['search_placeholder', 'type', 'state', 'collected', 'from', 'to', 'all', 'live', 'clear']),
    );
}

test('every new key exists in English and Spanish and is not the key itself (T-24)', function (string $key) {
    foreach (['en', 'es'] as $locale) {
        $full = 'invoices.index.'.$key;

        expect(Lang::has($full, $locale))->toBeTrue()
            ->and(Lang::get($full, [], $locale))->toBeString()->not->toBe($full)->not->toBe('');
    }
})->with(billingIndexKeys());

test('the index group and the navigation item have the same keys in both languages (T-24)', function () {
    foreach (['invoices', 'navigation'] as $file) {
        $english = array_keys(Arr::dot(require lang_path('en/'.$file.'.php')));
        $spanish = array_keys(Arr::dot(require lang_path('es/'.$file.'.php')));

        expect($spanish)->toEqualCanonicalizing($english);
    }
});

test('placeholders match between English and Spanish (T-24)', function (string $key) {
    $placeholders = fn (string $locale): array => collect(preg_match_all('/:[a-z_]+/', (string) Lang::get('invoices.index.'.$key, [], $locale), $matches) ? $matches[0] : [])->sort()->values()->all();

    expect($placeholders('es'))->toBe($placeholders('en'));
})->with(['summary', 'send.sent_original', 'send.sent_copy']);

test('the Billing label is Billing in English and Facturación in Spanish (T-24)', function () {
    expect(Lang::get('navigation.items.invoices', [], 'en'))->toBe('Billing')
        ->and(Lang::get('navigation.items.invoices', [], 'es'))->toBe('Facturación');
});

test('the summary has a singular and a plural form (T-24)', function () {
    foreach (['en', 'es'] as $locale) {
        expect(trans_choice('invoices.index.summary', 1, [], $locale))->toContain('1')
            ->and(trans_choice('invoices.index.summary', 3, [], $locale))->toContain('3')
            ->and(trans_choice('invoices.index.summary', 1, [], $locale))->not->toBe(trans_choice('invoices.index.summary', 3, [], $locale));
    }
});

test('the rendered page prints no raw lang key in either language (T-24)', function (string $locale) {
    BillingList::prepare();
    BillingList::standard();
    $actor = MarkAsPaidUi::actor(['invoices.view', 'invoices.send', 'orders.view'], $locale);
    test()->actingAs($actor);

    $html = Livewire::test(Index::class)->html();

    expect($html)->not->toContain('invoices.index.')
        ->and($html)->not->toContain('invoices.panel.')
        ->and($html)->not->toContain('invoices.badges.')
        ->and($html)->not->toContain('orders.invoice_send.');
})->with(['en', 'es']);
