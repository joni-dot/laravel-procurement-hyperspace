<?php

namespace App\Modules\Sourcing\Http\Requests;

use App\Modules\Ppr\Models\Package;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Suppliers\PackageSupplierChecks;
use App\Modules\Srm\Models\Supplier;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePackageSupplierRequest extends FormRequest
{
    public const int MAX_NOTE_LENGTH = 500;

    private ?Supplier $supplier = null;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::enum(QuoteStatus::class)],
            'note' => ['nullable', 'string', 'max:'.self::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status' => __('Choose a quote status from the list.'),
            'supplier_id.*' => __('Choose a supplier from the list.'),
            'note.max' => __('Keep the note to :max characters or fewer.', ['max' => self::MAX_NOTE_LENGTH]),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('supplier_id')) {
                return;
            }

            /** @var Package $package */
            $package = $this->route('package');
            $this->supplier = Supplier::query()->find($this->integer('supplier_id'));
            $whyNot = PackageSupplierChecks::whyNotAdded($this->supplier, $package->id);

            if ($whyNot !== null) {
                $validator->errors()->add('supplier_id', $whyNot);
            }
        }];
    }

    /**
     * The validated supplier.
     */
    public function supplier(): Supplier
    {
        return $this->supplier ??= Supplier::query()->findOrFail($this->integer('supplier_id'));
    }
}
