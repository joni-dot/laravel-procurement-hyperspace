<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the fields another system sent for a package, over the package as it is now: fields it didn't send keep
 * what people saved meanwhile.
 */
class ChangeOpenPackage
{
    public function __construct(private readonly LockOpenPackage $lockOpenPackage) {}

    /**
     * @param  array<string, mixed>  $fields  only the fields sent, checked
     * @return bool whether anything changed
     *
     * @throws ValidationException when the category was removed after the fields were checked
     */
    public function handle(Package $package, array $fields): bool
    {
        return DB::transaction(function () use ($package, $fields): bool {
            $current = $this->lockOpenPackage->handle($package);
            $this->keepCategory($current, $fields['category_id'] ?? null);
            $current->fill($fields);
            $changes = $current->isDirty();
            $current->save();

            return $changes;
        });
    }

    /**
     * Locks the chosen category, so nobody removes it before the package is saved with it.
     */
    private function keepCategory(Package $package, mixed $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        $exists = ProjectCategory::query()->where('project_id', $package->project_id)->whereKey($categoryId)->sharedLock()->value('id') !== null;

        if (! $exists) {
            throw ValidationException::withMessages(['category_id' => PackageApiFields::messages()['category_id.exists']]);
        }
    }
}
