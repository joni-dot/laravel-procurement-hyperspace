<?php

namespace App\Modules\Ppr\Actions\Projects;

use App\Audit\AuditLog;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMilestone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RemoveProjectMilestone
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * Removes the milestone together with every package's dates and lead time for it.
     * The need date stays, because lead times count back from it.
     *
     * @throws ValidationException
     */
    public function handle(ProjectMilestone $milestone): void
    {
        DB::transaction(function () use ($milestone) {
            // Waits for a need date being moved right now, so the check below sees the result.
            Project::query()->whereKey($milestone->project_id)->lockForUpdate()->first();
            $milestone->refresh();

            if ($milestone->is_need_date) {
                throw ValidationException::withMessages([
                    'milestone' => __('This milestone is the need date. Make another milestone the need date first.'),
                ]);
            }

            $this->recordPackageDatesRemoved($milestone);
            $milestone->delete();
        });
    }

    /**
     * The database removes the packages' dates with the milestone, without model events, so each package's
     * history records here what it lost: one insert per 500 packages.
     */
    private function recordPackageDatesRemoved(ProjectMilestone $milestone): void
    {
        $definition = PackageMilestone::auditDefinition();

        $entries = PackageMilestone::query()
            ->where('project_milestone_id', $milestone->id)
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'package_id', ...PackageMilestone::DATE_FIELDS])
            ->map(function (object $row) use ($definition, $milestone): array {
                $changes = [];

                foreach (PackageMilestone::DATE_FIELDS as $field) {
                    if ($row->{$field} !== null) {
                        $changes[$field] = [$row->{$field}, null];
                    }
                }

                return [
                    'definition' => $definition,
                    'event' => 'deleted',
                    'subject_id' => (int) $row->id,
                    'changes' => $changes,
                    'context' => ['project_id' => $milestone->project_id, 'package_id' => (int) $row->package_id],
                    'label' => $milestone->name,
                ];
            })
            ->all();

        $this->auditLog->recordMany(array_values($entries));
    }
}
