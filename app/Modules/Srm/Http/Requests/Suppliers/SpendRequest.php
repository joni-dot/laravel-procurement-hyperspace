<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Concerns\AcceptsDecimalComma;
use App\Concerns\AcceptsWholeNumbers;
use App\Modules\Srm\Suppliers\SpendFields;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SpendRequest extends FormRequest
{
    use AcceptsDecimalComma, AcceptsWholeNumbers;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return SpendFields::rules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return SpendFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->wholeNumberMessages('year', __('Year'), SpendFields::FIRST_YEAR, SpendFields::lastYear()),
            ...$this->decimalCommaMessages(2, 'amount'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->acceptDecimalComma('amount');
        $this->acceptWholeNumbers('year');
    }
}
