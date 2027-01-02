<?php

namespace App\Modules\Srm\Actions\Spend;

use App\Modules\Srm\Api\WritableSupplier;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Support\Facades\DB;

/**
 * Sets a supplier's spend for a year for the API: adds the year or replaces its amount. An amount that is already
 * the same is not saved again, so it is no change in the audit log or for updated_since.
 */
class SaveSpend
{
    /**
     * @param  array{amount: string|int, currency_code: string}  $attributes
     */
    public function handle(int $supplierId, int $year, array $attributes): SupplierSpend
    {
        return DB::transaction(function () use ($supplierId, $year, $attributes): SupplierSpend {
            $supplier = WritableSupplier::lock($supplierId);

            $spend = $supplier->spends()->lockForUpdate()->firstOrNew(['year' => $year]);
            $spend->fill($attributes)->save();

            return $spend->setRelation('supplier', $supplier);
        });
    }
}
