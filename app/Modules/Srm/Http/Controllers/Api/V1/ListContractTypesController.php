<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Models\ContractType;
use Illuminate\Http\JsonResponse;

/**
 * The company's contract types, the `contract_type` of each contract. A company has a handful, so no paging.
 */
class ListContractTypesController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $types = ContractType::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return response()->json(['data' => $types->map(fn (ContractType $type) => ['id' => $type->id, 'name' => $type->name])]);
    }
}
