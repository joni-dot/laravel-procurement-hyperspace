<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Srm\Suppliers\SpendFields;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/**
 * A supplier's spend for the year in the address. The limits are the spend form's (SpendFields), but the amount is
 * plain JSON: a number, or a decimal string with a dot. The form's decimal comma is for people.
 */
class SaveSpendRequest extends JsonWriteRequest
{
    private const array WRITABLE = ['amount', 'currency_code'];

    protected function writableFields(): array
    {
        return self::WRITABLE;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $rules = Arr::only(SpendFields::rules(), self::WRITABLE);

        // Laravel also takes "+5", "5.", ".5" and "-0" for numbers. Last, so a number below zero is told so.
        return [...$rules, 'amount' => [...$rules['amount'], 'regex:/^[0-9]+(\.[0-9]+)?$/D']];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                if (! SpendFields::takesYear((int) $this->route('year'))) {
                    $validator->errors()->add('year', __(':label must be a whole number from :min to :max.', [
                        'label' => __('Year'), 'min' => SpendFields::FIRST_YEAR, 'max' => SpendFields::lastYear(),
                    ]));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $plainNumber = __('Send a number with a decimal point and at most 2 decimals, such as 1234.56.');

        return array_fill_keys(['amount.numeric', 'amount.decimal', 'amount.regex'], $plainNumber);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return SpendFields::attributes();
    }

    /**
     * @return array{amount: string|int, currency_code: string}
     */
    public function spendAttributes(): array
    {
        /** @var array{amount: string|int, currency_code: string} */
        return $this->validated();
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $amount = $this->body()['amount'] ?? null;

        // PHP writes a float as text with 14 digits, which would round a large amount; JSON keeps every digit.
        if (is_float($amount) && is_finite($amount)) {
            // Adding zero turns the number -0 into 0.
            $this->json()->set('amount', json_encode($amount + 0.0, JSON_THROW_ON_ERROR));
        }
    }
}
