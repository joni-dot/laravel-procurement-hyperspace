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
     * for each other here, so the second sees what the first saved. A record the app adds meanwhile waits too,
     * because PostgreSQL checks its link to the supplier.
     */
    public static function lock(int $supplierId): Supplier
    {
        $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplierId);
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
