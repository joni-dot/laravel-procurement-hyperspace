<?php

namespace App\Modules\Ppr\Http\Requests\Projects;

use App\Concerns\AcceptsWholeNumbers;
use App\Modules\Ppr\Concerns\ProjectValidationRules;
use App\Modules\Ppr\Enums\NumberSeparator;
use App\Modules\Ppr\Numbering\PackageNumberFormat;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectNumberingRequest extends FormRequest
{
    use AcceptsWholeNumbers, ProjectValidationRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'number_prefix' => ['nullable', 'string', 'max:10', self::CODE_PATTERN],
            'number_includes_project_code' => ['required', 'boolean'],
            'number_includes_category' => ['required', 'boolean'],
            'number_separator' => ['required', Rule::enum(NumberSeparator::class)],
            'number_padding' => ['required', 'integer', 'between:1,'.PackageNumberFormat::MAX_DIGITS],
            'number_start' => ['required', 'integer', 'between:1,'.PackageNumberFormat::MAX_FIRST_NUMBER],
            'sub_number_separator' => ['required', Rule::enum(NumberSeparator::class)->only(NumberSeparator::forSubNumbers())],
            'sub_number_padding' => ['required', 'integer', 'between:1,'.PackageNumberFormat::MAX_SUB_DIGITS],
        ];
    }

    /**
     * Named as the Numbering page labels them.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'number_prefix' => __('prefix'),
            'number_includes_project_code' => __('include the project code'),
            'number_includes_category' => __('include the category code'),
            'number_separator' => __('separator'),
            'sub_number_separator' => __('sub-package separator'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'number_prefix.regex' => __('Use only the letters A–Z and digits in the prefix.'),
            ...$this->wholeNumberMessages('number_padding', __('Digits'), 1, PackageNumberFormat::MAX_DIGITS),
            ...$this->wholeNumberMessages('number_start', __('First number'), 1, PackageNumberFormat::MAX_FIRST_NUMBER),
            ...$this->wholeNumberMessages('sub_number_padding', __('Sub-package digits'), 1, PackageNumberFormat::MAX_SUB_DIGITS),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->acceptWholeNumbers('number_padding', 'number_start', 'sub_number_padding');
    }
}
