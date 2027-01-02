<?php

namespace App\Modules\Sourcing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Actions\CheckRisksWhenChosenSupplierChanges;
use App\Modules\Sourcing\Actions\SavePackageSupplier;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Http\Requests\StorePackageSupplierRequest;
use App\Modules\Sourcing\Http\Requests\UpdatePackageSupplierRequest;
use App\Modules\Sourcing\Models\PackageSupplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * The suppliers asked for a quote on a package, and the one chosen. Anyone who may edit the package manages them.
 */
class PackageSupplierController extends Controller
{
    public function __construct(private readonly CheckRisksWhenChosenSupplierChanges $checkRisks) {}

    public function store(StorePackageSupplierRequest $request, Project $project, Package $package, SavePackageSupplier $savePackageSupplier): RedirectResponse
    {
        $supplier = $request->supplier();
        $candidate = (new PackageSupplier)->forceFill(['package_id' => $package->id, 'supplier_id' => $supplier->id]);
        // The audit log names the entry after them; they are already loaded.
        $candidate->setRelation('package', $package)->setRelation('supplier', $supplier);
        $status = $request->enum('status', QuoteStatus::class) ?? QuoteStatus::Asked;

        $savePackageSupplier->handle($candidate, ['status' => $status, 'note' => $request->validated('note')]);
        $this->checkRisks->handle($package, null, $status, $request->user()->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name added.', ['name' => $supplier->name])]);

        return to_route('projects.packages.show', [$project, $package]);
    }

    public function update(UpdatePackageSupplierRequest $request, Project $project, Package $package, PackageSupplier $packageSupplier, SavePackageSupplier $savePackageSupplier): RedirectResponse
    {
        $status = $request->enum('status', QuoteStatus::class) ?? $packageSupplier->status;

        // The status it had just before the save, read under the package's lock, not when the page was opened.
        $previousStatus = $savePackageSupplier->handle($packageSupplier, ['status' => $status, 'note' => $request->validated('note')]);
        $this->checkRisks->handle($package, $previousStatus, $status, $request->user()->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier saved.')]);

        return to_route('projects.packages.show', [$project, $package]);
    }

    public function destroy(Request $request, Project $project, Package $package, PackageSupplier $packageSupplier): RedirectResponse
    {
        // Read again under the package's lock, like a save: someone may have chosen it since it was loaded.
        $removedStatus = DB::transaction(function () use ($package, $packageSupplier): QuoteStatus {
            Package::query()->whereKey($package->id)->lockForUpdate()->value('id');
            $packageSupplier->refresh()->delete();

            return $packageSupplier->status;
        });
        $this->checkRisks->handle($package, $removedStatus, null, $request->user()->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier removed from the package.')]);

        return to_route('projects.packages.show', [$project, $package]);
    }
}
