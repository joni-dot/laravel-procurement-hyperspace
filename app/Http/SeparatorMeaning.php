<?php

namespace App\Http;

/**
 * What the one separator in a number like "2,125" meant, when the person said so: two thousand one hundred
 * and twenty-five, or two with three decimals (DecimalText::couldBeThousands()). A form refuses such a number
 * unless it is told which one was meant.
 */
enum SeparatorMeaning: string
{
    case Thousands = 'thousands';
    case Decimals = 'decimals';

    /**
     * The normalized number read the chosen way. Numbers that can't be a thousand stay as they are.
     */
    public function read(string $normalized): string
    {
        if ($this === self::Decimals || ! DecimalText::couldBeThousands($normalized)) {
            return $normalized;
        }

        return str_replace('.', '', $normalized);
    }
}
