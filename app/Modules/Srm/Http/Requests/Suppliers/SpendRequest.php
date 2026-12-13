<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Concerns\AcceptsDecimalComma;
use App\Concerns\AcceptsWholeNumbers;
use App\Modules\Srm\Enums\Currency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SpendRequest extends FormRequest
{
    use AcceptsDecimalComma, AcceptsWholeNumbers;

    private const int FIRST_YEAR = 2000;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:'.self::FIRST_YEAR.','.now()->year],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'currency_code' => ['required', Rule::enum(Currency::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'currency_code' => __('currency'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->wholeNumberMessages('year', __('Year'), self::FIRST_YEAR, now()->year),
            ...$this->decimalCommaMessages(2, 'amount'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->acceptDecimalComma('amount');
        $this->acceptWholeNumbers('year');
    }
}
