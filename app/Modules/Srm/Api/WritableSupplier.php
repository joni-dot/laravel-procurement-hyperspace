<?php

namespace App\Modules\Srm\Api;

use App\Modules\Srm\Models\Supplier;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * In the app an archived supplier and its records are read-only until a person restores it (SupplierPolicy::update),
 * so the API refuses to change them too.
 */
final class WritableSupplier
{
    /**
     * Call inside the transaction that saves. Requests of one system that change the same supplier's records wait
     * for each other here, so the second sees what the first saved, and so does archiving the supplier.
     *
     * A record a person adds in the app meanwhile doesn't wait, so the caller must expect one; only a certificate
     * with a number does, as SaveCertificate takes this lock itself before it adds one. "For update" would
     * make it wait, as PostgreSQL checks its link to the supplier after adding it: a request that then adds the same
     * record waits for the person's, and the person's for the request, until the database ends one of them.
     */
    public static function lock(int $supplierId): Supplier
    {
        $supplier = Supplier::query()->lock('for no key update')->findOrFail($supplierId);
        self::refuseArchived($supplier);

        return $supplier;
    }

    public static function refuseArchived(Supplier $supplier): void
    {
        if ($supplier->isArchived()) {
            throw new ConflictHttpException(__('This supplier is archived. Restore it in the app to make changes.'));
        }
    }
}
