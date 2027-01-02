<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackages;
use App\Modules\Ppr\Http\Requests\Api\V1\ChangePackagesRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\PackageResource;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use Illuminate\Http\JsonResponse;

/**
 * Fields and dates of many packages at once, for a system that syncs a project: one request and one risk check
 * instead of one for each package.
 */
class ChangePackagesController extends Controller
{
    public function __invoke(ChangePackagesRequest $request, int $project, ChangeOpenPackages $changePackages): JsonResponse
    {
        $rows = $request->rows();
        $changedIds = $changePackages->handle($request->project(), $rows);

        if ($changedIds !== []) {
            CheckProjectRisks::dispatch($project, savedPackageIds: $changedIds);
        }

        return response()->json(PackageResource::readMany($request->project(), array_column($rows, 'id')));
    }
}
