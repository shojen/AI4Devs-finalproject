<?php

// Story 0110 (R-4) -- InvoiceValidationRules::invoiceFilterRules(), keyed by the ListInvoices filter
// names: type, state, collected, issued_from, issued_to, search. Phase 3 red step: the method does not
// exist yet. The rules accept the empty default ('' or absent) for every filter.

use App\Concerns\InvoiceValidationRules;
use Illuminate\Support\Facades\Validator;

/**
 * The rules of one filter, read through a throwaway class that uses the trait (the method is protected).
 *
 * @return array<int, mixed>
 */
function invoiceFilterRulesOf(string $filter): array
{
    $harness = new class
    {
        use InvoiceValidationRules;

        /**
         * @return array<string, array<int, mixed>>
         */
        public function all(): array
        {
            return $this->invoiceFilterRules();
        }
    };

    return $harness->all()[$filter] ?? [];
}

/**
 * Whether the value passes the filter's rules.
 */
function invoiceFilterPasses(string $filter, mixed $value): bool
{
    return Validator::make([$filter => $value], [$filter => invoiceFilterRulesOf($filter)])->passes();
}

test('the rules cover exactly the six filters', function () {
    $harness = new class
    {
        use InvoiceValidationRules;

        /**
         * @return list<string>
         */
        public function keys(): array
        {
            return array_keys($this->invoiceFilterRules());
        }
    };

    expect($harness->keys())->toEqualCanonicalizing(['type', 'state', 'collected', 'issued_from', 'issued_to', 'search']);
});

test('every filter accepts its documented valid values', function (string $filter, string $value) {
    expect(invoiceFilterPasses($filter, $value))->toBeTrue();
})->with([
    'type empty' => ['type', ''],
    'type standard' => ['type', 'standard'],
    'type corrective' => ['type', 'corrective'],
    'state empty' => ['state', ''],
    'state live' => ['state', 'live'],
    'state voided' => ['state', 'voided'],
    'collected empty' => ['collected', ''],
    'collected yes' => ['collected', 'yes'],
    'collected no' => ['collected', 'no'],
    'from empty' => ['issued_from', ''],
    'from a date' => ['issued_from', '2026-03-01'],
    'from a leap day' => ['issued_from', '2028-02-29'],
    'to a date' => ['issued_to', '2026-03-31'],
    'search empty' => ['search', ''],
    'search a word' => ['search', 'Lopez'],
    'search with wildcards' => ['search', '50%_\\'],
    'search of 100 characters' => ['search', str_repeat('a', 100)],
]);

test('every filter refuses values outside its documented set', function (string $filter, mixed $value) {
    expect(invoiceFilterPasses($filter, $value))->toBeFalse();
})->with([
    'type unknown' => ['type', 'x'],
    'type wrong case' => ['type', 'Standard'],
    'type array' => ['type', ['standard']],
    'state corrective is not a state' => ['state', 'corrective'],
    'state unknown' => ['state', 'x'],
    'state array' => ['state', ['live']],
    'collected maybe' => ['collected', 'maybe'],
    'collected one' => ['collected', '1'],
    'collected true' => ['collected', 'true'],
    'from garbage' => ['issued_from', 'zzz'],
    'from month 13' => ['issued_from', '2026-13-01'],
    'from impossible day' => ['issued_from', '2026-02-30'],
    'from european format' => ['issued_from', '01/03/2026'],
    'from array' => ['issued_from', ['2026-03-01']],
    'to garbage' => ['issued_to', 'zzz'],
    'to impossible day' => ['issued_to', '2027-02-29'],
    'search of 101 characters' => ['search', str_repeat('a', 101)],
    'search array' => ['search', ['a']],
]);
