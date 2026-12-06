<?php

namespace App\Modules\Srm\Compliance;

use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Collection;

/**
 * Works out which required certificates each active supplier is missing.
 * Uses two queries however many suppliers are checked.
 */
class RequiredCertificates
{
    /**
     * @param  Collection<int, Supplier>  $suppliers
     * @return array<int, list<string>> Missing certificate type names, keyed by supplier ID.
     */
    public function missingFor(Collection $suppliers): array
    {
        return array_map(
            fn (Collection $types) => array_values($types->map(fn (CertificateType $type) => $type->name)->all()),
            $this->missingTypesFor($suppliers),
        );
    }

    /**
     * @param  Collection<int, Supplier>  $suppliers
     * @return array<int, list<int>> Missing certificate type IDs in ascending order, keyed by supplier ID.
     */
    public function missingTypeIdsFor(Collection $suppliers): array
    {
        return array_map(
            fn (Collection $types) => array_values($types->map(fn (CertificateType $type) => $type->id)->sort()->all()),
            $this->missingTypesFor($suppliers),
        );
    }

    /**
     * @param  Collection<int, Supplier>  $suppliers
     * @return array<int, Collection<int, CertificateType>> Missing types ordered by name, keyed by supplier ID.
     */
    private function missingTypesFor(Collection $suppliers): array
    {
        $activeSupplierIds = $suppliers
            ->filter(fn (Supplier $supplier) => $supplier->status === SupplierStatus::Active)
            ->map(fn (Supplier $supplier) => $supplier->id)
            ->values()
            ->all();

        $requiredTypes = CertificateType::query()->where('is_required', true)->orderBy('name')->get(['id', 'name']);

        if ($activeSupplierIds === [] || $requiredTypes->isEmpty()) {
            return [];
        }

        $validTypeIdsBySupplier = Certificate::query()
            ->currentlyValid()
            ->whereIn('supplier_id', $activeSupplierIds)
            ->whereIn('certificate_type_id', $requiredTypes->pluck('id'))
            ->get(['supplier_id', 'certificate_type_id'])
            ->groupBy('supplier_id')
            ->map(fn (Collection $certificates) => $certificates->pluck('certificate_type_id')->all());

        $missing = [];

        foreach ($activeSupplierIds as $supplierId) {
            $validTypeIds = $validTypeIdsBySupplier->get($supplierId, []);
            $missingTypes = $requiredTypes
                ->reject(fn (CertificateType $type) => in_array($type->id, $validTypeIds, true))
                ->values();

            if ($missingTypes->isNotEmpty()) {
                $missing[$supplierId] = $missingTypes;
            }
        }

        return $missing;
    }
}
