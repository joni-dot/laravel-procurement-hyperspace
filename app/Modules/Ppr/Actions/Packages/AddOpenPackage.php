<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Adds a package another system sent, with all its fields at once. Nothing is added below a finished package.
 */
class AddOpenPackage
{
    public function __construct(
        private readonly LockOpenPackage $lockOpenPackage,
        private readonly LockChosenCategory $lockChosenCategory,
        private readonly CreatePackage $createPackage,
    ) {}

    /**
     * @param  array<string, mixed>  $fields  only the fields sent, checked
     *
     * @throws ConflictHttpException when the parent is finished
     * @throws ValidationException when the parent or category is gone since the fields were checked
     */
    public function handle(Project $project, array $fields): Package
    {
        return DB::transaction(function () use ($project, $fields): Package {
            // The project before the parent, in the order AssignPackageNumber takes them. The other way round, a
            // person and a system adding below the same package could each wait for the other.
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $parent = isset($fields['parent_id']) ? $this->lockParent($project, (int) $fields['parent_id']) : null;

            return $this->createPackage->handle(
                project: $project,
                title: $fields['title'],
                category: $this->category($project, $fields, $parent),
                parent: $parent,
                details: Arr::except($fields, ['title', 'category_id', 'parent_id']),
            );
        });
    }

    private function lockParent(Project $project, int $parentId): Package
    {
        $parent = $project->packages()->find($parentId)
            ?? throw ValidationException::withMessages(['parent_id' => PackageApiFields::messages()['parent_id.exists']]);

        return $this->lockOpenPackage->handle($parent);
    }

    /**
     * A sub-package gets its parent's category unless another one, or none, was sent.
     *
     * @param  array<string, mixed>  $fields
     */
    private function category(Project $project, array $fields, ?Package $parent): ?ProjectCategory
    {
        if (! array_key_exists('category_id', $fields)) {
            return $parent?->category;
        }

        return $fields['category_id'] === null ? null : $this->lockChosenCategory->handle($project->id, (int) $fields['category_id']);
    }
}
