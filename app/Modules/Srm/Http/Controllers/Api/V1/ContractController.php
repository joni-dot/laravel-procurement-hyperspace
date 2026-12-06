<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Http\Requests\Api\V1\ListContractsRequest;
use App\Modules\Srm\Http\Resources\Api\V1\ContractResource;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\JsonResponse;

/**
 * Every contract of the client's company: a client with "Read contracts" reads them all, as a buyer does in the app.
 * The contract is looked up here instead of by route model binding, which would read every column, the value too.
 */
class ContractController extends Controller
{
    /**
     * Ordered by id with a cursor, so a system reading page after page never skips or repeats a contract.
     */
    public function index(ListContractsRequest $request): JsonResponse
    {
        $contracts = Contract::query()
            ->tap(ContractResource::selectWhatItShows(...))
            ->unless($request->boolean('include_archived'), fn ($query) => $query->whereIn('supplier_id', Supplier::query()->select('id')->whereNull('archived_at')))
            ->when($request->validated('supplier_id') !== null, fn ($query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->validated('contract_type_id') !== null, fn ($query) => $query->where('contract_type_id', $request->integer('contract_type_id')))
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->validated('action_by_before'), fn ($query, $day) => $query->where('action_by', '<', $day))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => $contracts->getCollection()->map(fn (Contract $contract) => new ContractResource($contract)),
            'next_cursor' => $contracts->nextCursor()?->encode(),
        ]);
    }

    public function show(int $contract): ContractResource
    {
        return new ContractResource(Contract::query()->tap(ContractResource::selectWhatItShows(...))->findOrFail($contract));
    }
}
