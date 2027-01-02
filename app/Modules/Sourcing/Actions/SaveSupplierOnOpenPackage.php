<?php

namespace App\Modules\Sourcing\Actions;

use App\Modules\Ppr\Actions\Packages\LockOpenPackage;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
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

            return $this->savePackageSupplier->handle($candidate, $status === null ? [] : ['status' => $status]);
        });

        $this->checkRisks->handle($candidate->package, $before, $candidate->status, changedById: null);
    }
}
