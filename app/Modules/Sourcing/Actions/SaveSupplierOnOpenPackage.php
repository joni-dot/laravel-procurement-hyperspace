<?php

namespace App\Modules\Sourcing\Actions;

use App\Modules\Ppr\Actions\Packages\LockOpenPackage;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Sourcing\Suppliers\PackageSupplierChecks;
use App\Modules\Srm\Http\Resources\Api\V1\SupplierSummary;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Adds a supplier to a package, or changes where it stands, for another system: only while the package isn't
 * finished, and never its note. Nobody in the app made the change, so the risk check leaves nobody out of its
 * notifications.
 */
class SaveSupplierOnOpenPackage
{
    public function __construct(
        private readonly LockOpenPackage $lockOpenPackage,
        private readonly SavePackageSupplier $savePackageSupplier,
        private readonly CheckRisksWhenChosenSupplierChanges $checkRisks,
    ) {}

    /**
     * @param  PackageSupplier  $candidate  with its package loaded; afterwards it holds what is saved, with its supplier
     * @param  QuoteStatus|null  $status  null: none was sent, so nothing changes
     *
     * @throws ConflictHttpException when the package is finished
     * @throws ValidationException when the supplier may not be added or chosen
     * @throws ModelNotFoundException when someone else took it off the package meanwhile
     */
    public function handle(PackageSupplier $candidate, ?QuoteStatus $status): void
    {
        $before = DB::transaction(function () use ($candidate, $status): ?QuoteStatus {
            $this->lockOpenPackage->handle($candidate->package);
            $this->checkSupplier($candidate, $status);

            return $this->savePackageSupplier->handle($candidate, $status === null ? [] : ['status' => $status]);
        });

        $this->checkRisks->handle($candidate->package, $before, $candidate->status, changedById: null);
    }

    /**
     * Checked here, under a lock, and not with the other fields: nobody can archive or block the supplier between the
     * check and the save.
     */
    private function checkSupplier(PackageSupplier $candidate, ?QuoteStatus $status): void
    {
        $supplier = Supplier::query()
            ->select([...explode(',', SupplierSummary::COLUMNS), 'status'])
            ->sharedLock()
            ->find($candidate->supplier_id);
        $candidate->setRelation('supplier', $supplier);

        if (! $candidate->exists) {
            $this->refuseIf(PackageSupplierChecks::whyNotAdded($supplier, $candidate->package_id), 'supplier_id');
        } elseif ($status === QuoteStatus::Chosen) {
            $candidate->status = PackageSupplier::query()->whereKey($candidate->id)->valueOrFail('status');
            $this->refuseIf(PackageSupplierChecks::whyNotChosen($candidate), 'status');
        }
    }

    private function refuseIf(?string $whyNot, string $field): void
    {
        if ($whyNot !== null) {
            throw ValidationException::withMessages([$field => $whyNot]);
        }
    }
}
