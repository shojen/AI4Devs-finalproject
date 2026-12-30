<?php

namespace App\Concerns;

/**
 * Turns a client-typed value into an int without ever failing (story 0113). For quantities only, never for a
 * money value: those stay decimal strings.
 */
trait ConvertsTypedIntegers
{
    /**
     * The result of a plain `(int)` cast for every ordinary value (`'2.9'` is 2, `'5abc'` is 5, `''` is 0).
     * PHP 8.5 warns (and so throws) when that cast gets a float or float-string no int can hold, so anything
     * from 1e9 up saturates to one billion, sign kept: a value the caller's own rules refuse or clamp.
     */
    protected function clientInteger(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $value = (float) $value;
        }

        if (! is_float($value) || is_nan($value)) {
            return 0;
        }

        if (abs($value) >= 1e9) {
            return $value < 0 ? -1_000_000_000 : 1_000_000_000;
        }

        return (int) $value;
    }
}
