<?php

namespace App\Modules\Ppr\Actions\Projects;

use App\Audit\AuditLog;
use App\Modules\Ppr\Enums\MoveDirection;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMilestone;
use Illuminate\Support\Facades\DB;

class MoveProjectMilestone
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * Swaps the milestone with its neighbour. At the start or end of the list nothing changes.
     */
    public function handle(ProjectMilestone $milestone, MoveDirection $direction): void
    {
        DB::transaction(function () use ($milestone, $direction) {
            // Another change to the list at the same moment would otherwise work from an outdated order.
            Project::query()->whereKey($milestone->project_id)->lockForUpdate()->first();

            $positions = ProjectMilestone::query()
                ->where('project_id', $milestone->project_id)
                ->orderBy('position')
                ->orderBy('id')
                ->pluck('position', 'id');

            $ids = $positions->keys()->all();
            $from = array_search($milestone->id, $ids, true);
            $to = $from === false ? null : $from + $direction->step();

            if ($to === null || ! isset($ids[$to])) {
                return;
            }

            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

            // Numbering the whole list 0, 1, 2… also closes gaps left by removed milestones.
            foreach ($ids as $position => $id) {
                if ((int) $positions[$id] !== $position) {
                    ProjectMilestone::query()->whereKey($id)->update(['position' => $position]);
                }
            }

            // The move is what the person did; the renumbering of the others is how the order is kept.
            $definition = ProjectMilestone::auditDefinition();
            $this->auditLog->record($definition, "moved_{$direction->value}", $milestone->id, [], $definition->contextOf($milestone), $definition->labelOf($milestone));
        });
    }
}
