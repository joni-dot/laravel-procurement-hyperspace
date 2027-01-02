<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Models\Project;
use App\Rules\NotBoolean;
use Closure;
use Illuminate\Validation\Rule;

/**
 * The fields of a package another system may set, and their rules. Owner, buyer, notes and risk flags are for
 * people, and so is closing or cancelling: it ends the warnings and reminders of the package and all below it.
 */
final class PackageApiFields
{
    public const array WRITABLE = ['title', 'description', 'category_id', 'status', 'purchase_type', 'quantity', 'unit'];

    /**
     * @param  Project|null  $project  null only to list the fields, without the checks that need the project
     * @return array<string, list<mixed>>
     */
    public static function rules(?Project $project, bool $isTopLevel): array
    {
        $fields = PackageFields::rules($project, $isTopLevel);

        return [
            ...$fields,
            'category_id' => ['bail', new NotBoolean, ...$fields['category_id']],
            'status' => ['bail', 'required', Rule::enum(PackageStatus::class), self::isNotFinished()],
            'quantity' => ['nullable', 'numeric', 'decimal:0,'.PackageFields::QUANTITY_DECIMALS, 'gt:0', 'max:'.PackageFields::MAX_QUANTITY],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            ...PackageFields::messages(),
            'category_id.exists' => __('This category is not part of the project.'),
            'quantity.decimal' => __('Use at most :decimals decimals.', ['decimals' => PackageFields::QUANTITY_DECIMALS]),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return ['category_id' => __('category')];
    }

    /**
     * A JSON number with decimals arrives as a float. PHP's own text of a float keeps 14 digits, which would round
     * a large quantity without a word, so it is written out in full here.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    public static function tidy(array $fields): array
    {
        if (is_float($fields['quantity'] ?? null)) {
            $fields['quantity'] = json_encode($fields['quantity']);
        }

        return $fields;
    }

    private static function isNotFinished(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && PackageStatus::tryFrom($value)?->isFinished()) {
                $fail(__('A package is closed or cancelled only by a person, in the app.'));
            }
        };
    }
}
