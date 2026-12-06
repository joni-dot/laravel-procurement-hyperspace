<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Compliance\RequiredCertificates;
use App\Modules\Srm\Http\Requests\Api\V1\ListMissingCertificatesRequest;
use App\Modules\Srm\Http\Resources\Api\V1\SupplierSummary;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\JsonResponse;

/**
 * The suppliers the supplier dashboard counts as missing certificates: active, not archived, and without a
 * currently valid certificate of a required type. The list filter picks them in SQL; RequiredCertificates
 * names what each one misses, the same rule the supplier pages use.
 */
class ListMissingCertificatesController extends Controller
{
    public function __invoke(ListMissingCertificatesRequest $request, RequiredCertificates $requiredCertificates): JsonResponse
    {
        $suppliers = Supplier::query()
            ->select([...explode(',', SupplierSummary::COLUMNS), 'status'])
            ->whereNull('archived_at')
            ->missingRequiredCertificates($request->filled('certificate_type_id') ? $request->integer('certificate_type_id') : null)
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        $missingTypeIds = $requiredCertificates->missingTypeIdsFor($suppliers->getCollection());

        return response()->json([
            'data' => $suppliers->getCollection()->map(fn (Supplier $supplier) => [
                'supplier' => SupplierSummary::of($supplier),
                'certificate_type_ids' => $missingTypeIds[$supplier->id] ?? [],
            ]),
            'next_cursor' => $suppliers->nextCursor()?->encode(),
        ]);
    }
}
