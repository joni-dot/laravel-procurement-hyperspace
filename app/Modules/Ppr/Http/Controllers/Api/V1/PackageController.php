<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Actions\Packages\AddOpenPackage;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackage;
use App\Modules\Ppr\Api\FindsPickedProjects;
use App\Modules\Ppr\Http\Requests\Api\V1\AddPackageRequest;
use App\Modules\Ppr\Http\Requests\Api\V1\ChangePackageRequest;
use App\Modules\Ppr\Http\Requests\Api\V1\ListPackagesRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\PackageResource;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Packages\PackageApiFields;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
        $reference = $request->validated('external_reference');
        [$schedules, $risks] = PackageResource::workOut($project, $today);
        $packages = $project->packages()
            ->tap(PackageResource::selectWhatItShows(...))
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($reference !== null, fn ($query) => $query->where('external_reference', $reference))
            ->when($request->validated('category_id') !== null, fn ($query) => $query->where('category_id', $request->integer('category_id')))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            // Only packages worked out above: one added in the meantime is there on the next read.
            ->whereIntegerInRaw('id', array_keys(array_filter($risks, $request->findsRisk(...))))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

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
     * Nobody in the app added the package, so the risk check leaves nobody out of its notifications.
     */
    public function store(AddPackageRequest $request, int $project, AddOpenPackage $addOpenPackage): JsonResponse
    {
        $package = $this->refusingATakenReference(fn () => $addOpenPackage->handle($request->project(), $request->fields()));
        CheckProjectRisks::dispatch($project, savedPackageIds: [$package->id]);

        return PackageResource::read($request->project(), $package->id)
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.projects.packages.show', [$project, $package->id]));
    }

    /**
     * The fields a system may set; the milestone dates have an address of their own (ChangePackageMilestonesController).
     * Nobody in the app made the change, so the risk check leaves nobody out of its notifications.
     */
    public function update(ChangePackageRequest $request, int $project, int $package, ChangeOpenPackage $changeOpenPackage): PackageResource
    {
        if ($this->refusingATakenReference(fn () => $changeOpenPackage->handle($request->package(), $request->fields()))) {
            CheckProjectRisks::dispatch($project, savedPackageIds: [$package]);
        }

        return PackageResource::read($request->project(), $package);
    }

    /**
     * The reference is checked before saving, but another request (a system retrying after a timeout) can save the
     * same one in between. The database refuses it; the system gets the same answer as for any taken reference.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     */
    private function refusingATakenReference(Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'packages_external_reference_unique') {
                throw $exception;
            }

            throw ValidationException::withMessages(['external_reference' => PackageApiFields::referenceTakenMessage()]);
        }
    }
}
