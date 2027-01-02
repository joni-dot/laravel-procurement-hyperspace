<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Concerns\ShortensLongLists;
use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierFields;
use App\Modules\Srm\Suppliers\SupplierRecordChecks;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A supplier another system adds (POST) or changes (PATCH). The fields are checked as in the supplier form
 * (SupplierFields and SupplierRecordChecks). A change is checked as the supplier will be, its current values with
 * the sent ones over them, so a business ID is checked against the country it will have; but only the fields sent
 * are checked, so an old value that a rule no longer allows doesn't block other changes.
 */
class WriteSupplierRequest extends JsonWriteRequest
{
    use ShortensLongLists;

    /** Status, archiving, risk, the responsible buyer and notes stay decisions people make in the app. */
    public const array WRITABLE = [
        'name', 'supplier_number', 'country_code', 'business_id', 'vat_number',
        'street_address', 'postal_code', 'city', 'website', 'email', 'phone',
        'payment_terms', 'currency_code', 'delivery_term', 'delivery_place', 'category_ids',
    ];

    /** @var Collection<int, Category>|null the chosen categories; null when none were sent */
    private ?Collection $categories = null;

    protected function writableFields(): array
    {
        return self::WRITABLE;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $rules = SupplierRecordChecks::rules($this->supplier()?->id, $this->validationData()['country_code'] ?? null);

        return Arr::only($rules, $this->fieldsToCheck());
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                if (array_key_exists('category_ids', $this->body())) {
                    $this->categories = SupplierRecordChecks::chosenCategories($validator, $this->body()['category_ids']);
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return SupplierFields::messages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return SupplierFields::attributes();
    }

    /**
     * The supplier as it will be: what is stored, with what was sent over it.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $current = $this->supplier()?->attributesToArray() ?? [];

        return [...Arr::only($current, array_diff(self::WRITABLE, ['category_ids'])), ...$this->body()];
    }

    protected function prepareForValidation(): void
    {
        $this->refuseArchivedSupplier();
        parent::prepareForValidation();
        $this->shortenLongLists(['category_ids' => SupplierRecordChecks::MAX_CATEGORIES]);

        // Only what was sent is tidied: tidy() also fills in fields that were left out.
        $this->json()->replace([...$this->body(), ...array_intersect_key(SupplierFields::tidy($this->body()), $this->body())]);
    }

    /**
     * Only the fields that were sent, checked and tidied; the categories apart.
     *
     * @return array<string, mixed>
     */
    public function supplierAttributes(): array
    {
        return Arr::except(Arr::only($this->validated(), array_keys($this->body())), 'category_ids');
    }

    /**
     * @return Collection<int, Category>|null the chosen categories; null leaves them as they are
     */
    public function categories(): ?Collection
    {
        return $this->categories;
    }

    /**
     * A new supplier is checked whole. A change checks the fields sent, and the business ID the supplier keeps when
     * its country changes, as the business ID's form depends on the country.
     *
     * @return list<string>
     */
    private function fieldsToCheck(): array
    {
        if ($this->supplier() === null) {
            return [...self::WRITABLE, 'category_ids.*'];
        }

        $sent = array_values(array_intersect(self::WRITABLE, array_keys($this->body())));

        return [
            ...$sent,
            ...(in_array('country_code', $sent, true) && ! in_array('business_id', $sent, true) ? ['business_id'] : []),
            ...(in_array('category_ids', $sent, true) ? ['category_ids.*'] : []),
        ];
    }

    private function supplier(): ?Supplier
    {
        $supplier = $this->route('supplier');

        return $supplier instanceof Supplier ? $supplier : null;
    }

    /**
     * In the app an archived supplier is read-only until a person restores it (SupplierPolicy::update).
     */
    private function refuseArchivedSupplier(): void
    {
        if ($this->supplier()?->isArchived()) {
            throw new ConflictHttpException(__('This supplier is archived. Restore it in the app to make changes.'));
        }
    }
}
