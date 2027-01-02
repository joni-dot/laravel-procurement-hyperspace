<?php

namespace App\Modules\Sourcing\Actions;

use App\Modules\Ppr\Models\Package;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Sourcing\Suppliers\PackageSupplierChecks;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a supplier to a package, or changes its status, its note or both. Choosing a supplier moves the one chosen
 * before back to "Offer received", so a package keeps at most one.
 */
class SavePackageSupplier
{
    /**
     * The package's row stays locked until the save is done, so when two people change the package's suppliers
     * at once, the saves happen one after the other: the second choice wins instead of hitting the database's
     * one-chosen rule, and the same supplier can't be added twice.
     *
     * A saved one is read again inside the lock: it was loaded before, and someone may have changed its status
     * meanwhile (choosing another supplier moves it back to "Offer received"). Saved from the old copy, choosing it
     * again would look like no change and leave the package with no chosen supplier. Only the fields saved are read:
     * the API changes the status without ever reading the note, and a note left out keeps what it says now.
     *
     * @param  PackageSupplier  $candidate  a new one with its package and supplier set, or one already saved
     * @param  array{status?: QuoteStatus, note?: string|null}  $fields  the fields to save; a new one needs its status
     * @return QuoteStatus|null its status just before this save; null for a new one
     *
     * @throws ValidationException when someone else added the same supplier meanwhile
     * @throws ModelNotFoundException when someone else removed it meanwhile
     */
    public function handle(PackageSupplier $candidate, array $fields): ?QuoteStatus
    {
        return DB::transaction(function () use ($candidate, $fields): ?QuoteStatus {
            Package::query()->whereKey($candidate->package_id)->lockForUpdate()->value('id');

            if (! $candidate->exists && PackageSupplierChecks::isOnThePackage($candidate->supplier_id, $candidate->package_id)) {
                throw ValidationException::withMessages(['supplier_id' => __('This supplier is already on the package.')]);
            }

            $previousStatus = $candidate->exists ? $this->readAgain($candidate, $fields)->status : null;

            if (($fields['status'] ?? null) === QuoteStatus::Chosen) {
                $this->unchooseOthers($candidate);
            }

            $candidate->fill($fields)->save();

            return $previousStatus;
        });
    }

    /**
     * @param  array{status?: QuoteStatus, note?: string|null}  $fields
     */
    private function readAgain(PackageSupplier $candidate, array $fields): PackageSupplier
    {
        $current = PackageSupplier::query()
            ->select(array_unique(['id', 'status', 'updated_at', ...array_keys($fields)]))
            ->findOrFail($candidate->id);

        return $candidate->setRawAttributes([...$candidate->getAttributes(), ...$current->getAttributes()], sync: true);
    }

    private function unchooseOthers(PackageSupplier $candidate): void
    {
        // Saved one by one (there is at most one), so the audit log records the change.
        PackageSupplier::query()
            ->select(['id', 'package_id', 'supplier_id', 'status'])
            ->where('package_id', $candidate->package_id)
            ->where('status', QuoteStatus::Chosen)
            ->when($candidate->exists, fn ($others) => $others->whereKeyNot($candidate->id))
            ->with('supplier:id,name')
            ->get()
            ->each(function (PackageSupplier $other) use ($candidate): void {
                $other->setRelation('package', $candidate->package);
                $other->status = QuoteStatus::OfferReceived;
                $other->save();
            });
    }
}
