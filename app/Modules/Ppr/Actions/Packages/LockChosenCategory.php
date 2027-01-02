<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Validation\ValidationException;

/**
 * Locks the category chosen for a package, so nobody removes it before the package is saved with it.
 *
 * Must run inside a database transaction.
 */
class LockChosenCategory
{
    /**
     * @param  string|null  $refusal  the message when the category is gone, if not the API's
     *
     * @throws ValidationException when the category was removed after the fields were checked
     */
    public function handle(int $projectId, int $categoryId, ?string $refusal = null): ProjectCategory
    {
        return ProjectCategory::query()->where('project_id', $projectId)->sharedLock()->find($categoryId)
            ?? throw ValidationException::withMessages(['category_id' => $refusal ?? PackageApiFields::messages()['category_id.exists']]);
    }
}
