<?php

namespace App\Modules\Sourcing\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Api\FindsPickedProjects;
use App\Modules\Sourcing\Actions\SaveSupplierOnOpenPackage;
use App\Modules\Sourcing\Http\Requests\Api\V1\AddPackageSupplierRequest;
use App\Modules\Sourcing\Http\Requests\Api\V1\ChangePackageSupplierRequest;
use App\Modules\Sourcing\Http\Requests\Api\V1\ListPackageSuppliersRequest;
use App\Modules\Sourcing\Http\Resources\Api\V1\PackageSupplierResource;
use App\Modules\Sourcing\Models\PackageSupplier;
use Illuminate\Http\JsonResponse;

/**
 * The suppliers on the packages of a project picked for the client, and where each stands. Taking one off a package
 * is done only by people, in the app.
 */
class PackageSupplierController extends Controller
{
    use FindsPickedProjects;

    /**
     * Archived and blocked suppliers and cancelled and closed packages are included, as the package page keeps
     * them. Ordered by id with a cursor, so a system reading page after page never skips or repeats one.
     */
    public function index(ListPackageSuppliersRequest $request, int $project): JsonResponse
    {
        $project = $this->pickedProject($request, $project);
        $packageSuppliers = PackageSupplier::query()
            ->tap(PackageSupplierResource::selectWhatItShows(...))
            ->whereIn('package_id', $project->packages()->select('id'))
            ->when($request->validated('package_id') !== null, fn ($query) => $query->where('package_id', $request->integer('package_id')))
            ->when($request->validated('supplier_id') !== null, fn ($query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => $packageSuppliers->getCollection()->map(fn (PackageSupplier $each) => new PackageSupplierResource($each)),
            'next_cursor' => $packageSuppliers->nextCursor()?->encode(),
        ]);
    }

    public function store(AddPackageSupplierRequest $request, SaveSupplierOnOpenPackage $saveSupplier): JsonResponse
    {
        $packageSupplier = $request->candidate();
        $saveSupplier->handle($packageSupplier, $request->status());

        return (new PackageSupplierResource($packageSupplier))->response()->setStatusCode(201);
    }

    public function update(ChangePackageSupplierRequest $request, SaveSupplierOnOpenPackage $saveSupplier): PackageSupplierResource
    {
        $packageSupplier = $request->candidate();
        $saveSupplier->handle($packageSupplier, $request->status());

        return new PackageSupplierResource($packageSupplier);
    }
}
