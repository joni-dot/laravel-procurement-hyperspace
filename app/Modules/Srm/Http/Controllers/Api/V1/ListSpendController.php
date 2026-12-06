<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Http\Requests\Api\V1\ListSpendRequest;
use App\Modules\Srm\Http\Resources\Api\V1\SpendResource;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Http\JsonResponse;

/**
 * Every supplier's spend per year in the client's company: a client with "Read spend" reads it all, as a buyer does
 * in the app. Ordered by id with a cursor, so a system reading page after page never skips or repeats a row.
 */
class ListSpendController extends Controller
{
    public function __invoke(ListSpendRequest $request): JsonResponse
    {
        $spend = SupplierSpend::query()
            ->tap(SpendResource::selectWhatItShows(...))
            ->unless($request->boolean('include_archived'), fn ($query) => $query->whereIn('supplier_id', Supplier::query()->select('id')->whereNull('archived_at')))
            ->when($request->validated('supplier_id') !== null, fn ($query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->validated('year') !== null, fn ($query) => $query->where('year', $request->integer('year')))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => $spend->getCollection()->map(fn (SupplierSpend $each) => new SpendResource($each)),
            'next_cursor' => $spend->nextCursor()?->encode(),
        ]);
    }
}
