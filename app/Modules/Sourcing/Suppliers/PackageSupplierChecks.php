<?php

namespace App\Modules\Sourcing\Suppliers;

use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Supplier;

/**
 * Which suppliers may be added to a package, and which may become its chosen one: the same for the package page and
 * for the API. Each answers with the reason why not, or null when it is allowed.
 */
final class PackageSupplierChecks
{
    /**
     * Only the company's own suppliers that may be bought from, each once per package. Another company's
     * supplier gets the same answer as one that doesn't exist, so nothing about it is revealed.
     *
     * @param  Supplier|null  $supplier  looked up in the open company; null when it has none with the id sent
     */
    public static function whyNotAdded(?Supplier $supplier, int $packageId): ?string
    {
        if ($supplier === null) {
            return __('Choose a supplier from the list.');
        }

        if ($supplier->isArchived()) {
            return __('Archived suppliers cannot be added.');
        }

        if ($supplier->status === SupplierStatus::Blocked) {
            return __('Blocked suppliers cannot be added.');
        }

        if (self::isOnThePackage($supplier->id, $packageId)) {
            return __('This supplier is already on the package.');
        }

        return null;
    }

    /**
     * A supplier archived or blocked after it was added stays listed, but can't become the chosen one.
     * One already chosen keeps its status, so its note can still be changed.
     */
    public static function whyNotChosen(PackageSupplier $candidate): ?string
    {
        if ($candidate->status === QuoteStatus::Chosen) {
            return null;
        }

        if ($candidate->supplier->isArchived()) {
            return __('Archived suppliers cannot be chosen.');
        }

        if ($candidate->supplier->status === SupplierStatus::Blocked) {
            return __('Blocked suppliers cannot be chosen.');
        }

        return null;
    }

    public static function isOnThePackage(int $supplierId, int $packageId): bool
    {
        return PackageSupplier::query()->where('package_id', $packageId)->where('supplier_id', $supplierId)->exists();
    }
}
