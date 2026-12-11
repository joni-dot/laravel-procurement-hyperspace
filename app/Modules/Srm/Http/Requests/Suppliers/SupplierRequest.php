<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Concerns\ShortensLongLists;
use App\Forms\FormVersion;
use App\Forms\ReportsOutdatedFormFirst;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierEditForm;
use App\Modules\Srm\Suppliers\SupplierFields;
use App\Modules\Srm\Suppliers\SupplierRecordChecks;
use App\Rules\ActiveBuyerOrAdmin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Used both for creating and for updating a supplier. The fields' own rules live in SupplierFields,
 * shared with the file import, and the checks that look at the database in SupplierRecordChecks, shared
 * with the API; this adds the responsible buyer, which only people choose.
 */
class SupplierRequest extends FormRequest
{
    use ReportsOutdatedFormFirst, ShortensLongLists;

    /** @var Collection<int, Category> the chosen categories, read by the check that they exist */
    private Collection $categories;

    /**
     * The route lets people who may edit suppliers through (SupplierPolicy::useEditForm), so a form of a supplier
     * archived after it was opened is told so before any field error, like any outdated form.
     */
    public function authorize(): bool
    {
        $supplier = $this->route('supplier');

        if (! $supplier instanceof Supplier) {
            return true;
        }

        SupplierEditForm::ensureNotArchived($supplier);

        return $this->user()?->can('update', $supplier) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $supplier = $this->route('supplier');
        $supplierId = $supplier instanceof Supplier ? $supplier->id : null;
        $rules = SupplierRecordChecks::rules($supplierId, $this->input('country_code'));
        $rules['responsible_user_id'][] = new ActiveBuyerOrAdmin;

        if ($supplierId !== null) {
            $rules[FormVersion::FIELD] = FormVersion::RULES;
        }

        return $rules;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $this->categories = SupplierRecordChecks::chosenCategories($validator, $this->input('category_ids'));
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...SupplierFields::messages(),
            'responsible_user_id.active_buyer_or_admin' => __('Choose a responsible buyer from the list.'),
            ...FormVersion::messages(SupplierEditForm::outdatedMessage()),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return SupplierFields::attributes();
    }

    protected function prepareForValidation(): void
    {
        $this->shortenLongLists(['category_ids' => SupplierRecordChecks::MAX_CATEGORIES]);
        $this->merge(SupplierFields::tidy($this->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function supplierAttributes(): array
    {
        return $this->safe()->except(['category_ids', FormVersion::FIELD]);
    }

    /**
     * The version of the edit form this save comes from (App\Forms\FormVersion).
     */
    public function formVersion(): string
    {
        return $this->string(FormVersion::FIELD)->value();
    }

    /**
     * The chosen categories: the form always sends its full choice, so none means none.
     *
     * @return Collection<int, Category>
     */
    public function categories(): Collection
    {
        return $this->categories;
    }

    protected function currentFormValues(): ?array
    {
        $supplier = $this->route('supplier');

        return $supplier instanceof Supplier ? SupplierEditForm::values($supplier) : null;
    }

    protected function outdatedFormMessage(): string
    {
        return SupplierEditForm::outdatedMessage();
    }
}
