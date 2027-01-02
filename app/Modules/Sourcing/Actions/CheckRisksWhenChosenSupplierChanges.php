<?php

namespace App\Modules\Sourcing\Actions;

use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Sourcing\Enums\QuoteStatus;

/**
 * The chosen supplier is part of the package's risk (SupplierAtRisk), so a change to which one is chosen is checked
 * like any other save of the package.
 */
class CheckRisksWhenChosenSupplierChanges
{
    /**
     * @param  QuoteStatus|null  $before  the supplier's status just before the save; null when it was added
     * @param  QuoteStatus|null  $after  its status now; null when it was taken off the package
     * @param  int|null  $changedById  whose save it was; null for another system
     */
    public function handle(Package $package, ?QuoteStatus $before, ?QuoteStatus $after, ?int $changedById): void
    {
        if ($before !== $after && in_array(QuoteStatus::Chosen, [$before, $after], true)) {
            CheckProjectRisks::dispatch($package->project_id, $changedById, savedPackageIds: [$package->id]);
        }
    }
}
