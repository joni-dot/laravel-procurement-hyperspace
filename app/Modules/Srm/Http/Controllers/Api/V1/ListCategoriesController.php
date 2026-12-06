<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Models\Category;
use Illuminate\Http\JsonResponse;

/**
 * The company's supplier categories, the names in each supplier's `categories`. A company has tens, so no paging.
 */
class ListCategoriesController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $categories = Category::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return response()->json(['data' => $categories->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name])]);
    }
}
