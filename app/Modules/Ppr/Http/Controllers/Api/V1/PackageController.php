<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Http\Requests\Api\V1\ListPackagesRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\PackageResource;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Risk\PackageRisk;
use App\Modules\Ppr\Risk\ProjectRisks;
use App\Modules\Ppr\Scheduling\ProjectSchedules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dates and risk are worked out for every package of the project, however few are returned: a package's
 * expected need date and float roll up from all the packages below it. A constant number of queries.
 */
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
        [$schedules, $risks] = $this->workOut($project, $today);

        return response()->json([
            'data' => $packages->getCollection()->map(fn (Package $package) => new PackageResource($package, $schedules, $risks[$package->id])),
            'next_cursor' => $packages->nextCursor()?->encode(),
            'as_of' => $today,
        ]);
    }

    public function show(Request $request, int $project, int $package): PackageResource
    {
        $project = $this->pickedProject($request, $project);
        $today = now('UTC')->toDateString();
        $package = $project->packages()->tap(PackageResource::selectWhatItShows(...))->findOrFail($package);
        [$schedules, $risks] = $this->workOut($project, $today);

        return (new PackageResource($package, $schedules, $risks[$package->id]))->additional(['as_of' => $today]);
    }

    /**
     * @param  string  $today  "YYYY-MM-DD" in UTC, read once per request
     * @return array{ProjectSchedules, array<int, PackageRisk>}
     */
    private function workOut(Project $project, string $today): array
    {
        $rows = ProjectRisks::packageRows($project)->get();
        $schedules = ProjectSchedules::for($project, $rows, $today);

        return [$schedules, ProjectRisks::fromRows($project, $rows, $schedules)];
    }
}
