<?php

namespace App\Modules\Srm\Suppliers;

use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The checks of one supplier against the company's other records: its numbers are unique and its categories exist.
 * The supplier form and the API share them; the file import looks the same things up in bulk instead.
 */
final class SupplierRecordChecks
{
    public const int MAX_CATEGORIES = 100;

    /**
     * SupplierFields' rules with the database checks added.
     *
     * @param  int|null  $supplierId  the supplier being changed, whose own numbers are no clash
     * @param  mixed  $countryCode  the country the supplier will have: a business ID is unique per country
     * @return array<string, array<mixed>>
     */
    public static function rules(?int $supplierId, mixed $countryCode): array
    {
        $rules = SupplierFields::rules();

        $rules['supplier_number'][] = Rule::unique(Supplier::class)->ignore($supplierId);
        $rules['business_id'][] = Rule::unique(Supplier::class)->where('country_code', $countryCode)->ignore($supplierId);

        return [
            ...$rules,
            'category_ids' => ['array', 'max:'.self::MAX_CATEGORIES],
            'category_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * Run after the rules. All the chosen categories are looked up at once, rather than one query for each, and
     * returned for the save and its audit entry. Row-level security keeps another company's categories out.
     *
     * @return Collection<int, Category> the chosen categories (id and name); none when the choice isn't valid
     */
    public static function chosenCategories(Validator $validator, mixed $ids): Collection
    {
        if (! is_array($ids) || $ids === [] || $validator->errors()->hasAny(['category_ids', 'category_ids.*'])) {
            return new Collection;
        }

        $categories = Category::query()->whereIn('id', array_map(intval(...), $ids))->get(['id', 'name']);

        if ($categories->count() !== count($ids)) {
            $validator->errors()->add('category_ids', __('Choose categories from the list.'));
        }

        return $categories;
    }
}
