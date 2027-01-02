<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Enums\PurchaseType;
use App\Modules\Ppr\Models\Project;
use App\Rules\KnownId;
use Illuminate\Validation\Rule;

/**
 * The rules for a package's own fields, the same for the edit form and the API. Each adds what is its own: who may
 * be owner or buyer and how a typed number is read (the form), which statuses a system may set (the API).
 */
final class PackageFields
{
    public const int MAX_QUANTITY = 99_999_999_999;

    public const int QUANTITY_DECIMALS = 3;

    /**
     * @param  Project|null  $project  null only to list the fields, without the checks that need the project
     * @param  bool  $isTopLevel  a top-level package's number can include its category code, so it must keep one
     * @param  list<int>|null  $categoryIds  the project's categories, when read before for many packages
     * @return array<string, list<mixed>>
     */
    public static function rules(?Project $project, bool $isTopLevel, ?array $categoryIds = null): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'category_id' => [
                Rule::requiredIf($project?->number_includes_category && $isTopLevel),
                'nullable',
                'integer',
                $categoryIds === null
                    ? Rule::exists('project_categories', 'id')->where('project_id', $project?->id)
                    : new KnownId($categoryIds, __('This category is not part of the project.')),
            ],
            'purchase_type' => ['nullable', Rule::enum(PurchaseType::class)],
            'unit' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * For a category chosen from a page's list: one that is gone was removed after the page was opened.
     */
    public static function categoryRemoved(): string
    {
        return __('This category was removed. Choose another one.');
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        // One message for both limits, so whichever was crossed, the person sees the whole range.
        $quantityRange = __('Enter a quantity above 0, at most :max.', ['max' => number_format(self::MAX_QUANTITY)]);

        return [
            'category_id.required' => __('Choose a category. It is part of the package number.'),
            'quantity.gt' => $quantityRange,
            'quantity.max' => $quantityRange,
        ];
    }
}
