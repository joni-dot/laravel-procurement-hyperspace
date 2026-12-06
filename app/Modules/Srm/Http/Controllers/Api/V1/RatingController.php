<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Http\Requests\Api\V1\ListRatingsRequest;
use App\Modules\Srm\Http\Resources\Api\V1\RatingResource;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use Illuminate\Http\JsonResponse;

/**
 * Every rating of the client's company, as everyone in the company sees them in the app.
 * The rating is looked up here instead of by route model binding, which would read every column, the comment too.
 */
class RatingController extends Controller
{
    /**
     * Ordered by id with a cursor, so a system reading page after page never skips or repeats a rating.
     */
    public function index(ListRatingsRequest $request): JsonResponse
    {
        $ratings = SupplierRating::query()
            ->tap(RatingResource::selectWhatItShows(...))
            ->unless($request->boolean('include_archived'), fn ($query) => $query->whereIn('supplier_id', Supplier::query()->select('id')->whereNull('archived_at')))
            ->when($request->validated('supplier_id') !== null, fn ($query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->validated('rated_since'), fn ($query, $day) => $query->where('rated_on', '>=', $day))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => $ratings->getCollection()->map(fn (SupplierRating $rating) => new RatingResource($rating)),
            'next_cursor' => $ratings->nextCursor()?->encode(),
        ]);
    }

    /**
     * Ratings of archived suppliers are found too, as the suppliers themselves are.
     */
    public function show(int $rating): RatingResource
    {
        return new RatingResource(SupplierRating::query()->tap(RatingResource::selectWhatItShows(...))->findOrFail($rating));
    }
}
