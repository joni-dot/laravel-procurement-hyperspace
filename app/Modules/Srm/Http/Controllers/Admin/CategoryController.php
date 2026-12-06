<?php

namespace App\Modules\Srm\Http\Controllers\Admin;

use App\Audit\AuditDefinition;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Modules\Srm\Http\Requests\Admin\CategoryRequest;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('srm/admin/categories/Index', [
            'categories' => Category::query()
                ->select(['id', 'name'])
                ->withCount('suppliers')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(CategoryRequest $request): RedirectResponse
    {
        Category::create($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category added.')]);

        return back();
    }

    public function update(CategoryRequest $request, Category $category): RedirectResponse
    {
        $category->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category renamed.')]);

        return back();
    }

    /**
     * Suppliers in this category are kept; they just lose the category, which their history records (the
     * database removes the links without model events).
     */
    public function destroy(Category $category, AuditLog $auditLog): RedirectResponse
    {
        DB::transaction(function () use ($category, $auditLog) {
            $auditLog->recordMany($this->suppliersLosing($category));
            $category->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category deleted.')]);

        return back();
    }

    /**
     * An "updated" entry for each supplier in the category, archived ones too, in two queries however many.
     *
     * @return list<array{definition: AuditDefinition<*>, event: string, subject_id: int, changes: array<string, array{0: mixed, 1: mixed}|null>, context: array<string, int|null>, label: string}>
     */
    private function suppliersLosing(Category $category): array
    {
        $definition = Supplier::auditDefinition();

        return array_values(Supplier::query()
            ->whereRelation('categories', 'categories.id', $category->id)
            ->with('categories:id,name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(function (Supplier $supplier) use ($definition, $category): array {
                $categories = $supplier->categories->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
                $before = $categories->pluck('name')->values()->all();
                $after = $categories->where('id', '!=', $category->id)->pluck('name')->values()->all();

                return [
                    'definition' => $definition,
                    'event' => 'updated',
                    'subject_id' => $supplier->id,
                    'changes' => ['categories' => [$before, $after === [] ? null : $after]],
                    'context' => ['supplier_id' => $supplier->id],
                    'label' => $supplier->name,
                ];
            })
            ->all());
    }
}
