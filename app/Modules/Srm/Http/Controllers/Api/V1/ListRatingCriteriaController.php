<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Models\RatingCriterion;
use Illuminate\Http\JsonResponse;

/**
 * A company has a handful of criteria, so the list comes whole, without paging. Retired criteria are listed
 * too: old ratings still have scores for them.
 */
class ListRatingCriteriaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $criteria = RatingCriterion::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'weight', 'retired_at']);

        return response()->json([
            'data' => $criteria->map(fn (RatingCriterion $criterion) => [
                'id' => $criterion->id,
                'name' => $criterion->name,
                'weight' => $criterion->weight,
                'retired' => $criterion->retired_at !== null,
            ]),
        ]);
    }
}
