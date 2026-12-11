<?php

namespace App\Http;

/**
 * Whole numbers as people type them: "07" is seven, as when copied from a date. Laravel's integer check
 * refuses a leading zero, so it is dropped first. Anything that isn't plain digits (a decimal, a space
 * inside, letters) stays as typed, so the usual checks refuse it rather than guess.
 */
final class WholeNumberText
{
    private const string PLAIN_WHOLE_NUMBER = '/^(-?)0*(\d+)$/D';

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value) || preg_match(self::PLAIN_WHOLE_NUMBER, trim($value), $parts) !== 1) {
            return $value;
        }

        return $parts[2] === '0' ? '0' : $parts[1].$parts[2];
    }
}
