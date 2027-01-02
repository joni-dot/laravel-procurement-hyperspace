<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Rules\NotBoolean;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The fields of a package another system may set, and their rules. Owner, buyer, notes and risk flags are for
 * people, and so is closing or cancelling: it ends the warnings and reminders of the package and all below it.
 */
final class PackageApiFields
{
    public const array WRITABLE = ['title', 'description', 'category_id', 'status', 'purchase_type', 'quantity', 'unit', 'external_reference'];

    /** The parent is part of the package's number, so it is chosen once. */
    public const array WRITABLE_WHEN_NEW = [...self::WRITABLE, 'parent_id'];

    public const int MAX_REFERENCE_LENGTH = 100;

    /**
     * @param  Project|null  $project  null only to list the fields, without the checks that need the project
     * @param  Package|null  $package  the package being changed, which may keep its own reference
     * @param  PackageRowLookups|null  $lookups  what the checks need from the project, when read before for many packages
     * @return array<string, list<mixed>>
     */
    public static function rules(?Project $project, bool $isTopLevel, ?Package $package = null, ?PackageRowLookups $lookups = null): array
    {
        // A package added before the numbers showed a category may have none, and may be sent back as it is.
        $hasNone = $package !== null && $package->category_id === null;
        $fields = PackageFields::rules($project, $isTopLevel && ! $hasNone, $lookups?->categoryIds);

        return [
            ...$fields,
            'category_id' => ['bail', new NotBoolean, ...$fields['category_id']],
            'status' => ['bail', 'required', ...self::statusRules()],
            'quantity' => ['nullable', 'numeric', 'decimal:0,'.PackageFields::QUANTITY_DECIMALS, 'gt:0', 'max:'.PackageFields::MAX_QUANTITY],
            'external_reference' => ['nullable', ...self::referenceRules($project, $package, $lookups)],
        ];
    }

    /**
     * Only the fields sent are checked, so an old value that a rule no longer allows doesn't block other changes.
     *
     * @param  list<array-key>  $sent  the fields sent
     * @return array<string, list<mixed>>
     */
    public static function rulesForChange(?Project $project, Package $package, array $sent, ?PackageRowLookups $lookups = null): array
    {
        return Arr::only(self::rules($project, $package->parent_id === null, $package, $lookups), $sent);
    }

    /**
     * A new package must come with its reference: a system that sends it again after a timeout would otherwise add a
     * second package, and the number that one took is never given again.
     *
     * @param  Project|null  $project  null only to list the fields, without the checks that need the project
     * @return array<string, list<mixed>>
     */
    public static function rulesForNew(?Project $project, bool $isTopLevel): array
    {
        return [
            ...self::rules($project, $isTopLevel),
            // Left out, the package starts as a draft, as in the app.
            'status' => ['bail', 'filled', ...self::statusRules()],
            'external_reference' => ['required', ...self::referenceRules($project)],
            'parent_id' => ['bail', new NotBoolean, 'nullable', 'integer', Rule::exists('packages', 'id')->where('project_id', $project?->id)],
        ];
    }

    /**
     * Whether the fields take away the category of a package whose number can show it. Ask again with the package
     * locked: the rules let a package without a category stay without, and a person may choose its first one after
     * they were checked.
     *
     * @param  array<string, mixed>  $fields  only the fields sent
     */
    public static function emptyCategoryOfMainPackage(Package $package, array $fields): bool
    {
        return array_key_exists('category_id', $fields) && $fields['category_id'] === null
            && $package->category_id !== null && $package->parent_id === null;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            ...PackageFields::messages(),
            'category_id.exists' => __('This category is not part of the project.'),
            'parent_id.exists' => __('This package is not part of the project.'),
            'external_reference.unique' => self::referenceTakenMessage(),
            'quantity.decimal' => __('Use at most :decimals decimals.', ['decimals' => PackageFields::QUANTITY_DECIMALS]),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return ['category_id' => __('category'), 'parent_id' => __('main package')];
    }

    public static function referenceTakenMessage(): string
    {
        return __('Another package of this project already has this reference.');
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

    /**
     * Laravel's "integer" rule takes an id written as "+2" too. As text the model would see another value than the 2
     * it has, and save and record a change that is none.
     *
     * @param  array<string, mixed>  $fields  checked
     * @return array<string, mixed>
     */
    public static function withWholeIds(array $fields): array
    {
        foreach (['category_id', 'parent_id'] as $id) {
            if (isset($fields[$id])) {
                $fields[$id] = (int) $fields[$id];
            }
        }

        return $fields;
    }

    /**
     * @return list<mixed>
     */
    private static function statusRules(): array
    {
        return [Rule::enum(PackageStatus::class), self::isNotFinished()];
    }

    /**
     * @return list<mixed>
     */
    private static function referenceRules(?Project $project, ?Package $package = null, ?PackageRowLookups $lookups = null): array
    {
        return [
            'string',
            'max:'.self::MAX_REFERENCE_LENGTH,
            $lookups === null
                ? Rule::unique('packages', 'external_reference')->where('project_id', $project?->id)->ignore($package?->id)
                : self::isNotTaken($lookups, $package),
        ];
    }

    private static function isNotTaken(PackageRowLookups $lookups, ?Package $package): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($lookups, $package): void {
            if (is_string($value) && $lookups->isTakenByAnother($value, $package)) {
                $fail(self::referenceTakenMessage());
            }
        };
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
