<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Support\Facades\DB;

/**
 * Adds a package. In the app just a title and a category are given, so many can be added quickly, and the other
 * details are filled in later; another system sends them along.
 */
class CreatePackage
{
    public function __construct(private readonly AssignPackageNumber $assignPackageNumber) {}

    /**
     * @param  array<string, mixed>  $details  the package's other own fields, checked
     */
    public function handle(Project $project, string $title, ?ProjectCategory $category, ?Package $parent = null, array $details = []): Package
    {
        return DB::transaction(function () use ($project, $title, $category, $parent, $details) {
            $package = new Package([...$details, 'title' => $title]);
            $package->project_id = $project->id;
            $package->category()->associate($category);

            $this->assignPackageNumber->handle($package, $project, $parent);

            $package->save();

            return $package;
        });
    }
}
