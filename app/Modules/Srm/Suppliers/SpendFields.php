<?php

namespace App\Modules\Srm\Suppliers;

use App\Modules\Srm\Enums\Currency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * How a supplier's spend in one year is checked, in the spend form and the API. A supplier has one amount per year.
 */
final class SpendFields
{
    public const int FIRST_YEAR = 2000;

    public static function lastYear(): int
    {
        return now()->year;
    }

    public static function takesYear(int $year): bool
    {
        return $year >= self::FIRST_YEAR && $year <= self::lastYear();
    }

    /**
     * @return array<string, list<ValidationRule|string|object>>
     */
    public static function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:'.self::FIRST_YEAR.','.self::lastYear()],
            // Bail: the minimum and maximum can't be compared with something that isn't a plain number.
            'amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'currency_code' => ['required', Rule::enum(Currency::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'currency_code' => __('currency'),
        ];
    }
}
