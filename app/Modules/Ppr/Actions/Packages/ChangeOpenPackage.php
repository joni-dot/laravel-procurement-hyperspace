<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the fields another system sent for a package, over the package as it is now: fields it didn't send keep
 * what people saved meanwhile.
 */
class ChangeOpenPackage
{
    public function __construct(
        private readonly LockOpenPackage $lockOpenPackage,
        private readonly LockChosenCategory $lockChosenCategory,
    ) {}

    /**
     * @param  array<string, mixed>  $fields  only the fields sent, checked
     * @param  bool  $isLocked  true when the caller holds the locks on the package, read since, and on its chosen category, and has checked that none it needs is emptied
     * @return bool whether anything changed
     *
     * @throws ValidationException when the category was removed, or the package got one it needs, after the fields were checked
     */
    public function handle(Package $package, array $fields, bool $isLocked = false): bool
    {
        return $isLocked
            ? $this->save($package, $fields)
            : DB::transaction(fn () => $this->save($this->lock($package, $fields), $fields));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function save(Package $package, array $fields): bool
    {
        $package->fill($fields);
        $changes = $package->isDirty();
        $package->save();

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function lock(Package $package, array $fields): Package
    {
        $current = $this->lockOpenPackage->handle($package);

        if (isset($fields['category_id'])) {
            $this->lockChosenCategory->handle($current->project_id, $fields['category_id']);
        } elseif (PackageApiFields::emptyCategoryOfMainPackage($current, $fields) && Project::query()->whereKey($current->project_id)->value('number_includes_category')) {
            throw ValidationException::withMessages(['category_id' => PackageApiFields::messages()['category_id.required']]);
        }

        return $current;
    }
}
