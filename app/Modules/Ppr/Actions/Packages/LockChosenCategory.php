<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Validation\ValidationException;

/**
 * Locks the category another system chose for a package, so nobody removes it before the package is saved with it.
 *
 * Must run inside a database transaction.
 */
class LockChosenCategory
{
    /**
     * @throws ValidationException when the category was removed after the fields were checked
     */
    public function handle(int $projectId, int $categoryId): ProjectCategory
    {
        return ProjectCategory::query()->where('project_id', $projectId)->sharedLock()->find($categoryId)
            ?? throw ValidationException::withMessages(['category_id' => PackageApiFields::messages()['category_id.exists']]);
    }
}
