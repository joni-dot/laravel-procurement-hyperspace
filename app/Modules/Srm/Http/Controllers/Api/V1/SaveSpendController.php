<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Actions\Spend\SaveSpend;
use App\Modules\Srm\Http\Requests\Api\V1\SaveSpendRequest;
use App\Modules\Srm\Http\Resources\Api\V1\SpendResource;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\JsonResponse;

/**
 * Sets a supplier's spend for a year. The address names the amount, so sending the same one twice changes nothing.
 */
class SaveSpendController extends Controller
{
    public function __invoke(SaveSpendRequest $request, Supplier $supplier, int $year, SaveSpend $saveSpend): JsonResponse
    {
        $spend = $saveSpend->handle($supplier->id, $year, $request->spendAttributes());

        return (new SpendResource($spend))
            ->response()
            ->setStatusCode($spend->wasRecentlyCreated ? 201 : 200);
    }
}
