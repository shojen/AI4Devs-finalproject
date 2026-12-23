<?php

// Story 0110 (T-3, T-3b, T-4, T-5, T-6, T-7) -- filters, URL state and pagination of
// App\Livewire\Invoices\Index. Phase 3 red step: the component does not exist yet.

use App\Livewire\Invoices\Index;
use App\Models\Invoice;
use App\Models\Order;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;

beforeEach(function () {
    BillingList::prepare();
});

/**
 * Six invoices of mixed kinds, newest first: FFF-6, EEE-5, DDD-4, CCC-3, AAA-1, BBB-2.
 * DDD-4 is a corrective of the collected CCC-3.
 */
function filterWorld(): void
{
    BillingList::standard(['number' => 'AAA-1', 'order_number' => 'ORD-100', 'recipient_name' => 'Ana Lopez', 'issued_at' => '2026-03-05 10:00:00']);
    BillingList::standard(['number' => 'BBB-2', 'order_number' => 'ORD-200', 'recipient_name' => 'Bruno Diaz', 'issued_at' => '2026-02-10 10:00:00', 'voided_at' => '2026-02-11 10:00:00']);
    $collected = Invoice::factory()->collected()->create(['number' => 'CCC-3', 'order_number' => 'ORD-300', 'recipient_name' => 'Carla 50% Ruiz', 'issued_at' => '2026-03-20 10:00:00']);
    BillingList::corrective($collected, ['number' => 'DDD-4', 'recipient_name' => 'Carla 50% Ruiz', 'issued_at' => '2026-03-25 10:00:00']);
    BillingList::standard(['number' => 'EEE-5', 'order_number' => 'ORD-500', 'recipient_name' => 'Eva a_b Sol', 'issued_at' => '2026-04-01 10:00:00']);
    BillingList::standard(['number' => 'FFF-6', 'order_number' => 'ORD-600', 'recipient_name' => 'Eva axb Sol', 'issued_at' => '2026-04-02 10:00:00']);
}

/**
 * The invoice numbers the component lists for the URL params, in order.
 *
 * @param  array<string, mixed>  $params
 * @return list<string>
 */
function filterNumbers(array $params): array
{
    $ids = BillingList::idsFiltered($params);

    return array_values(Invoice::query()->whereIn('id', $ids)->get()->sortBy(fn (Invoice $invoice): int => array_search($invoice->id, $ids, true))->pluck('number')->all());
}

// T-3, T-3b
test('each filter and combination lists exactly the matching invoices (T-3, T-3b)', function (array $params, array $expected) {
    filterWorld();
    BillingList::actor();

    expect(filterNumbers($params))->toBe($expected);
})->with([
    'no filter' => [[], ['FFF-6', 'EEE-5', 'DDD-4', 'CCC-3', 'AAA-1', 'BBB-2']],
    'type corrective' => [['type' => 'corrective'], ['DDD-4']],
    'type standard' => [['type' => 'standard'], ['FFF-6', 'EEE-5', 'CCC-3', 'AAA-1', 'BBB-2']],
    'state voided' => [['state' => 'voided'], ['BBB-2']],
    'state live never lists correctives' => [['state' => 'live'], ['FFF-6', 'EEE-5', 'CCC-3', 'AAA-1']],
    'collected no' => [['collected' => 'no'], ['FFF-6', 'EEE-5', 'AAA-1', 'BBB-2']],
    'collected yes includes the corrective of a collected invoice' => [['collected' => 'yes'], ['DDD-4', 'CCC-3']],
    'dates inclusive' => [['from' => '2026-03-05', 'to' => '2026-03-25'], ['DDD-4', 'CCC-3', 'AAA-1']],
    'date from only' => [['from' => '2026-04-01'], ['FFF-6', 'EEE-5']],
    'date to only' => [['to' => '2026-02-10'], ['BBB-2']],
    'number prefix' => [['q' => 'CC'], ['CCC-3']],
    'order number' => [['q' => 'ORD-200'], ['BBB-2']],
    'part of a customer name' => [['q' => 'Diaz'], ['BBB-2']],
    'combination of type, collected and date' => [['type' => 'standard', 'collected' => 'no', 'from' => '2026-03-01'], ['FFF-6', 'EEE-5', 'AAA-1']],
    'percent is literal' => [['q' => '50%'], ['DDD-4', 'CCC-3']],
    'underscore is literal' => [['q' => 'a_b'], ['EEE-5']],
    'nothing matches' => [['q' => 'zzz-none'], []],
]);

// T-4
test('every filter change returns to page 1 (T-4)', function (string $property, string $value) {
    $order = Order::factory()->create();

    for ($i = 0; $i < 30; $i++) {
        BillingList::standard(['recipient_name' => 'Same Name', 'number' => sprintf('FT-%03d', $i)], $order);
    }

    BillingList::actor();
    $component = Livewire::test(Index::class)->call('setPage', 2);
    expect($component->instance()->getPage())->toBe(2);

    $component->set($property, $value);

    expect($component->instance()->getPage())->toBe(1);
})->with([
    'type' => ['type', 'standard'],
    'state' => ['state', 'live'],
    'collected' => ['collected', 'no'],
    'from' => ['issuedFrom', '2020-01-01'],
    'to' => ['issuedTo', '2099-01-01'],
    'search' => ['search', 'Same'],
]);

test('clearFilters restores every default and page 1 (T-4)', function () {
    $order = Order::factory()->create();

    for ($i = 0; $i < 30; $i++) {
        BillingList::standard([], $order);
    }

    BillingList::actor();
    $component = Livewire::test(Index::class)
        ->set('type', 'standard')
        ->set('state', 'live')
        ->set('collected', 'no')
        ->set('issuedFrom', '2020-01-01')
        ->set('issuedTo', '2099-01-01')
        ->set('search', 'x')
        ->call('setPage', 2)
        ->call('clearFilters');

    $component->assertSet('type', '')
        ->assertSet('state', '')
        ->assertSet('collected', '')
        ->assertSet('issuedFrom', '')
        ->assertSet('issuedTo', '')
        ->assertSet('search', '');
    expect($component->instance()->getPage())->toBe(1)
        ->and($component->instance()->invoices->total())->toBe(30);
});

// T-5
test('bad URL state resets to the defaults without an exception (T-5)', function (array $params) {
    filterWorld();
    BillingList::actor();

    $component = Livewire::withQueryParams($params)->test(Index::class)->assertOk();

    $component->assertSet('type', '')
        ->assertSet('state', '')
        ->assertSet('collected', '')
        ->assertSet('issuedFrom', '')
        ->assertSet('issuedTo', '')
        ->assertSet('search', '');
    expect($component->instance()->invoices->total())->toBe(6);
})->with([
    'type' => [['type' => 'x']],
    'state' => [['state' => 'corrective']],
    'collected' => [['collected' => 'maybe']],
    'from' => [['from' => 'zzz']],
    'to' => [['to' => '2026-13-40']],
    'search of 101 characters' => [['q' => str_repeat('a', 101)]],
    'everything at once' => [['type' => 'x', 'state' => 'y', 'collected' => 'z', 'from' => 'zzz', 'to' => '2026-13-40', 'q' => str_repeat('a', 101)]],
]);

test('a negative or garbage page falls back to page 1 (T-5)', function (mixed $page) {
    filterWorld();
    BillingList::actor();

    $component = Livewire::withQueryParams(['page' => $page])->test(Index::class)->assertOk();

    expect($component->instance()->getPage())->toBe(1)
        ->and(BillingList::ids($component))->toHaveCount(6);
})->with([-3, 0, 'abc']);

test('a "to" date before the "from" date shows a field error and leaves the list unchanged (T-5)', function () {
    filterWorld();
    BillingList::actor();
    $component = Livewire::test(Index::class)->set('issuedFrom', '2026-03-01');
    $before = BillingList::ids($component);

    $component->set('issuedTo', '2026-02-01');

    expect($component->errors()->has('issuedTo') || $component->errors()->has('issuedFrom'))->toBeTrue()
        ->and(BillingList::ids($component))->toBe($before);
});

test('a link with "to" before "from" opens without an exception (T-5)', function () {
    filterWorld();
    BillingList::actor();

    Livewire::withQueryParams(['from' => '2026-03-31', 'to' => '2026-03-01'])->test(Index::class)->assertOk();
});

// T-6
test('valid URL filters are applied and the properties agree with the rows (T-6)', function () {
    filterWorld();
    BillingList::actor();

    $component = Livewire::withQueryParams([
        'type' => 'standard', 'state' => 'voided', 'collected' => 'no',
        'from' => '2026-02-01', 'to' => '2026-02-28', 'q' => 'Bruno',
    ])->test(Index::class);

    $component->assertSet('type', 'standard')
        ->assertSet('state', 'voided')
        ->assertSet('collected', 'no')
        ->assertSet('issuedFrom', '2026-02-01')
        ->assertSet('issuedTo', '2026-02-28')
        ->assertSet('search', 'Bruno');
    expect(BillingList::ids($component))->toHaveCount(1)
        ->and($component->html())->toContain('BBB-2')->not->toContain('AAA-1');
});

// T-7
test('26 invoices make a page of 25 and a second page of 1, and filters keep the paginator on the filtered set (T-7)', function () {
    $order = Order::factory()->create();

    for ($i = 0; $i < 26; $i++) {
        BillingList::standard($i < 5 ? ['voided_at' => now()] : [], $order);
    }

    BillingList::actor();
    $component = Livewire::test(Index::class);

    expect(BillingList::ids($component))->toHaveCount(25)
        ->and($component->instance()->invoices->total())->toBe(26)
        ->and($component->instance()->invoices->hasMorePages())->toBeTrue();

    $component->call('setPage', 2);
    expect(BillingList::ids($component))->toHaveCount(1);

    $filtered = Livewire::test(Index::class)->set('state', 'voided');
    expect(BillingList::ids($filtered))->toHaveCount(5)
        ->and($filtered->instance()->invoices->total())->toBe(5)
        ->and($filtered->instance()->invoices->hasMorePages())->toBeFalse();
});

test('the page number is read from the URL (T-7)', function () {
    $order = Order::factory()->create();

    for ($i = 0; $i < 26; $i++) {
        BillingList::standard([], $order);
    }

    BillingList::actor();
    $component = Livewire::withQueryParams(['page' => 2])->test(Index::class);

    expect($component->instance()->getPage())->toBe(2)
        ->and(BillingList::ids($component))->toHaveCount(1);
});
