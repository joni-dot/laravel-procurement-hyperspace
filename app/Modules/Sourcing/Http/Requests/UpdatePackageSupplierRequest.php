<?php

namespace App\Modules\Sourcing\Http\Requests;

use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Sourcing\Suppliers\PackageSupplierChecks;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePackageSupplierRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(QuoteStatus::class)],
            'note' => ['nullable', 'string', 'max:'.StorePackageSupplierRequest::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status' => __('Choose a quote status from the list.'),
            'note.max' => __('Keep the note to :max characters or fewer.', ['max' => StorePackageSupplierRequest::MAX_NOTE_LENGTH]),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('status') || $this->enum('status', QuoteStatus::class) !== QuoteStatus::Chosen) {
                return;
            }

            $whyNot = PackageSupplierChecks::whyNotChosen($this->candidate());

            if ($whyNot !== null) {
                $validator->errors()->add('status', $whyNot);
            }
        }];
    }

    private function candidate(): PackageSupplier
    {
        /** @var PackageSupplier */
        return $this->route('packageSupplier');
    }
}
