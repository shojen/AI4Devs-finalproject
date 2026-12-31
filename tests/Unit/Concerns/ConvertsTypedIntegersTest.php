<?php

// Story 0113 -- the edges of the typed-quantity conversion that a screen test cannot send or tell apart.

use App\Concerns\ConvertsTypedIntegers;

test('a typed value becomes an int without a warning, saturating from one billion up', function (mixed $value, int $expected) {
    $converter = new class
    {
        use ConvertsTypedIntegers;

        public function convert(mixed $value): int
        {
            return $this->clientInteger($value);
        }
    };

    expect($converter->convert($value))->toBe($expected);
})->with([
    'an int is returned as is' => [5_000_000_000, 5_000_000_000],
    'just below the bound' => ['999999999.9', 999_999_999],
    'at the bound' => ['1000000000', 1_000_000_000],
    'above the bound' => ['1000000001', 1_000_000_000],
    'at the negative bound' => ['-1000000001', -1_000_000_000],
    'infinity' => [INF, 1_000_000_000],
    'minus infinity' => [-INF, -1_000_000_000],
    'not a number' => [NAN, 0],
    'null' => [null, 0],
    'boolean' => [true, 0],
    'array' => [['1'], 0],
]);
