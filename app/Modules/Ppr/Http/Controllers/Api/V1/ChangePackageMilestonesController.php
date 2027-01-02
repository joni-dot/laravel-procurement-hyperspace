<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackageMilestones;
use App\Modules\Ppr\Http\Requests\Api\V1\ChangePackageMilestonesRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\PackageResource;
use App\Modules\Ppr\Jobs\CheckProjectRisks;

/**
 * Milestone dates and lead times from another system, such as an ERP that knows when an order was placed.
 */
class ChangePackageMilestonesController extends Controller
{
    public function __invoke(ChangePackageMilestonesRequest $request, int $project, int $package, ChangeOpenPackageMilestones $changeMilestones): PackageResource
    {
        if ($changeMilestones->handle($request->package(), $request->changes())) {
            CheckProjectRisks::dispatch($project, savedPackageIds: [$package]);
        }

        return PackageResource::read($request->project(), $package);
    }
}
