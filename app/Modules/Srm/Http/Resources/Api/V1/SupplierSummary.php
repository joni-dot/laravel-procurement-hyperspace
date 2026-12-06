<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\Supplier;

/**
 * Which supplier a certificate or contract belongs to, so a system with only "Read certificates" or "Read contracts"
 * can still tell them apart. The supplier's other details need "Read suppliers".
 */
final class SupplierSummary
{
    /** For eager loading: `->with('supplier:'.SupplierSummary::COLUMNS)`. */
    public const string COLUMNS = 'id,supplier_number,name,archived_at';

    /**
     * @return array{id: int, supplier_number: string|null, name: string, archived: bool}
     */
    public static function of(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'supplier_number' => $supplier->supplier_number,
            'name' => $supplier->name,
            'archived' => $supplier->archived_at !== null,
        ];
    }
}
