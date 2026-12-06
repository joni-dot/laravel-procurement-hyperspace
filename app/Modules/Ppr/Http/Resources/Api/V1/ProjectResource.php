<?php

namespace App\Modules\Ppr\Http\Resources\Api\V1;

use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Models\ProjectMilestone;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident. Members, numbering
 * settings and bookkeeping stay inside the app.
 *
 * @property Project $resource
 */
class ProjectResource extends JsonResource
{
    public const array COLUMNS = ['id', 'code', 'name', 'description', 'risk_amber_days', 'risk_red_days', 'created_at', 'updated_at'];

    /**
     * What toArray() reads, for with(): milestones in the order packages go through them, categories by code.
     *
     * @return array<string, Closure>
     */
    public static function relations(): array
    {
        return [
            'milestones' => fn (HasMany $milestones) => $milestones->select(['id', 'project_id', 'name', 'position', 'is_need_date']),
            'categories' => fn (HasMany $categories) => $categories->select(['id', 'project_id', 'code', 'name'])->orderBy('code')->orderBy('id'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $project = $this->resource;

        return [
            'id' => $project->id,
            'code' => $project->code,
            'name' => $project->name,
            'description' => $project->description,
            'risk_warnings' => [
                'amber_days' => $project->risk_amber_days,
                'red_days' => $project->risk_red_days,
            ],
            'milestones' => $project->milestones->map(fn (ProjectMilestone $milestone) => [
                'id' => $milestone->id,
                'name' => $milestone->name,
                'position' => $milestone->position,
                'is_need_date' => (bool) $milestone->is_need_date,
            ])->values(),
            'categories' => $project->categories->map(fn (ProjectCategory $category) => [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
            ])->values(),
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}
