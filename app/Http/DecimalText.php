<?php

namespace App\Http;

/**
 * Numbers as people type them: with a decimal comma, as in Finnish and most of Europe, or a dot. A comma
 * becomes a dot so the usual number checks apply, which makes "1,234" one point two three four. Anything
 * with more than one separator ("1 234,56", "1.234,56", "1,234.56") stays as typed, so those checks refuse
 * it rather than guess which one is the decimal point.
 */
final class DecimalText
{
    /** Digits, then at most one comma or dot and more digits. */
    private const string PLAIN_DECIMAL = '/^-?\d+(?:[.,]\d+)?$/D';

    /** One to three digits, then one separator and exactly three digits: "1,000" or "1.500". */
    private const string THOUSAND_OR_DECIMALS = '/^-?[1-9]\d{0,2}\.\d{3}$/D';

    /**
     * Groups of three digits after a first group that doesn't start with 0, each after a space, dot, comma or
     * apostrophe, perhaps with decimals: "1 234,56", "1.234.567", "1'234.50", and "1.000" (a normalized "1,000").
     */
    private const string THOUSANDS_GROUPED = "/^-?[1-9]\\d{0,2}(?:[ .,'\\x{00A0}\\x{202F}]\\d{3})+(?:[.,]\\d+)?$/Du";

    /**
     * Whether a normalized number could just as well be a thousand typed with a separator: "1,000" is one
     * thousand to many people and 1.000 to others. Matters only where three decimals are allowed.
     */
    public static function couldBeThousands(mixed $normalized): bool
    {
        return is_string($normalized) && preg_match(self::THOUSAND_OR_DECIMALS, $normalized) === 1;
    }

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return preg_match(self::PLAIN_DECIMAL, $trimmed) === 1 ? str_replace(',', '.', $trimmed) : $value;
    }

    /**
     * Whether the text looks like a number with separators between thousands, as typed or normalized.
     */
    public static function groupsThousands(mixed $value): bool
    {
        return is_string($value) && preg_match(self::THOUSANDS_GROUPED, trim($value)) === 1;
    }

    /**
     * Whether a normalized text is a plain number (digits, perhaps a minus and a decimal dot), whatever its
     * number of decimals: then only the decimals can be wrong.
     */
    public static function isPlainNumber(mixed $normalized): bool
    {
        if (is_int($normalized) || is_float($normalized)) {
            return is_finite($normalized);
        }

        return is_string($normalized) && preg_match(self::PLAIN_DECIMAL, $normalized) === 1;
    }
}
