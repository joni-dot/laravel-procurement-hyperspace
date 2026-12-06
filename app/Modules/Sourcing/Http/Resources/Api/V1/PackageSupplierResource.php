<?php

namespace App\Modules\Sourcing\Http\Resources\Api\V1;

use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Http\Resources\Api\V1\SupplierSummary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident. The note is free text
 * that stays inside the app, and is not even read from the database.
 *
 * @property PackageSupplier $resource
 */
class PackageSupplierResource extends JsonResource
{
    public const array COLUMNS = [
        'package_suppliers.id', 'package_suppliers.package_id', 'package_suppliers.supplier_id', 'package_suppliers.status',
        'package_suppliers.created_at', 'package_suppliers.updated_at',
    ];

    /**
     * The columns and relations toArray() reads, and nothing else.
     *
     * @param  Builder<PackageSupplier>  $packageSuppliers
     */
    public static function selectWhatItShows(Builder $packageSuppliers): void
    {
        $packageSuppliers->select(self::COLUMNS)->with('supplier:'.SupplierSummary::COLUMNS);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $packageSupplier = $this->resource;

        return [
            'id' => $packageSupplier->id,
            'package_id' => $packageSupplier->package_id,
            'supplier' => SupplierSummary::of($packageSupplier->supplier),
            'status' => $packageSupplier->status->value,
            'created_at' => $packageSupplier->created_at?->toIso8601String(),
            'updated_at' => $packageSupplier->updated_at?->toIso8601String(),
        ];
    }
}
