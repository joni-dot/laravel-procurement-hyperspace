<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackage;
use App\Modules\Ppr\Api\FindsPickedProjects;
use App\Modules\Ppr\Http\Requests\Api\V1\ChangePackageRequest;
use App\Modules\Ppr\Http\Requests\Api\V1\ListPackagesRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\PackageResource;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PackageController extends Controller
{
    use FindsPickedProjects;

    /** Per client, on top of the API's shared limit: reading a project of 3,000 packages takes 15 requests. */
    public const int REQUESTS_PER_MINUTE = 30;

    /**
     * Every package, cancelled and closed ones too, ordered by id with a cursor, so a system reading page
     * after page never skips or repeats one.
     */
    public function index(ListPackagesRequest $request, int $project): JsonResponse
    {
        $project = $this->pickedProject($request, $project);
        $today = now('UTC')->toDateString();
        $packages = $project->packages()
            ->tap(PackageResource::selectWhatItShows(...))
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());
        [$schedules, $risks] = PackageResource::workOut($project, $today);

        return response()->json([
            'data' => $packages->getCollection()->map(fn (Package $package) => new PackageResource($package, $schedules, $risks[$package->id])),
            'next_cursor' => $packages->nextCursor()?->encode(),
            'as_of' => $today,
        ]);
    }

    public function show(Request $request, int $project, int $package): PackageResource
    {
        return PackageResource::read($this->pickedProject($request, $project), $package);
    }

    /**
     * The fields a system may set; the milestone dates have an address of their own (ChangePackageMilestonesController).
     * Nobody in the app made the change, so the risk check leaves nobody out of its notifications.
     */
    public function update(ChangePackageRequest $request, int $project, int $package, ChangeOpenPackage $changeOpenPackage): PackageResource
    {
        if ($changeOpenPackage->handle($request->package(), $request->fields())) {
            CheckProjectRisks::dispatch($project, savedPackageIds: [$package]);
        }

        return PackageResource::read($request->project(), $package);
    }
}
