<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Http\Resources\Api\V1\CertificateTypeSummary;
use App\Modules\Srm\Models\CertificateType;
use Illuminate\Http\JsonResponse;

/**
 * A company has a handful of types, so the list comes whole, without paging.
 */
class ListCertificateTypesController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $types = CertificateType::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_required']);

        return response()->json([
            'data' => $types->map(CertificateTypeSummary::of(...)),
        ]);
    }
}
