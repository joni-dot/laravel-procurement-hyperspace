<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Audit\AuditLog;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\ProjectMilestone;
use App\Modules\Ppr\Packages\LockedMilestoneDates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saves a package's dates and lead times. Milestones left out keep theirs, and a milestone whose
 * values are all cleared loses its row, because a row exists only when something is filled in.
 */
class UpdatePackageMilestones
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * @param  list<array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}>  $rows
     * @param  bool  $mayChangePlannedDates  false keeps every planned date that is already set
     * @param  LockedMilestoneDates|null  $dates  given when the caller has read the package under a lock, and its dates since
     */
    public function handle(Package $package, array $rows, bool $mayChangePlannedDates, ?LockedMilestoneDates $dates = null): void
    {
        if ($dates !== null) {
            $changed = $this->save($package, $rows, $mayChangePlannedDates, $dates->filledIn($package->id), $dates->projectMilestones);

            // The caller may have saved the package's own fields just before, which gave it its time. Writing the
            // row a second time would make PostgreSQL lock its project and parent, which someone adding a
            // sub-package holds while waiting for this package.
            if ($changed && ! $package->wasChanged()) {
                $package->touchQuietly();
            }

            return;
        }

        DB::transaction(function () use ($package, $rows, $mayChangePlannedDates) {
            // Two people saving the same package at once would otherwise both add the same row, and the
            // planned-date rule must see the dates as they are when this save writes.
            Package::query()->whereKey($package->id)->lockForUpdate()->value('id');

            $milestoneIds = array_column($rows, 'id');
            $existing = $package->milestones()
                ->whereIn('project_milestone_id', $milestoneIds)
                ->get()
                ->keyBy('project_milestone_id');
            // Loaded once for the audit log, which names each row after its milestone.
            $projectMilestones = ProjectMilestone::query()
                ->where('project_id', $package->project_id)
                ->whereKey($milestoneIds)
                ->get(['id', 'name'])
                ->keyBy('id');

            if ($this->save($package, $rows, $mayChangePlannedDates, $existing, $projectMilestones)) {
                $package->touchQuietly();
            }
        });
    }

    /**
     * @param  list<array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}>  $rows
     * @param  Collection<int, PackageMilestone>  $existing  per project milestone
     * @param  Collection<int, ProjectMilestone>  $projectMilestones
     * @return bool whether anything changed: for a system that syncs by updated_at, the dates are part of the package
     */
    private function save(Package $package, array $rows, bool $mayChangePlannedDates, Collection $existing, Collection $projectMilestones): bool
    {
        $changed = false;

        foreach ($rows as $row) {
            $milestone = $existing->get($row['id']) ?? $this->newMilestone($package, $row['id']);
            $this->knowsItsRecords($milestone, $package, $projectMilestones);
            $this->fill($milestone, $row, $mayChangePlannedDates);
            $changed = $this->saveOrDelete($milestone) || $changed;
        }

        return $changed;
    }

    private function newMilestone(Package $package, int $projectMilestoneId): PackageMilestone
    {
        $milestone = $package->milestones()->make();
        $milestone->project_milestone_id = $projectMilestoneId;

        return $milestone;
    }

    /**
     * @param  Collection<int, ProjectMilestone>  $projectMilestones
     */
    private function knowsItsRecords(PackageMilestone $milestone, Package $package, Collection $projectMilestones): void
    {
        $milestone->setRelation('package', $package);
        $milestone->setRelation('projectMilestone', $projectMilestones->get($milestone->project_milestone_id));
    }

    /**
     * @param  array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}  $row
     */
    private function fill(PackageMilestone $milestone, array $row, bool $mayChangePlannedDates): void
    {
        $milestone->fill([
            'forecast_date' => $row['forecast_date'],
            'actual_date' => $row['actual_date'],
            'lead_days' => $row['lead_days'],
        ]);

        if ($mayChangePlannedDates || $milestone->planned_date === null) {
            $milestone->fill(['planned_date' => $row['planned_date']]);
        }
    }

    /**
     * @return bool whether anything changed
     */
    private function saveOrDelete(PackageMilestone $milestone): bool
    {
        if (! $milestone->isEmpty()) {
            $changes = $milestone->isDirty();
            $milestone->save();

            return $changes;
        }

        if ($milestone->exists) {
            $this->clear($milestone);

            return true;
        }

        return false;
    }

    /**
     * For the people reading the package's history, clearing every value is a change to the milestone's dates,
     * not the removal of a record: the row is only how the values are kept.
     */
    private function clear(PackageMilestone $milestone): void
    {
        $definition = PackageMilestone::auditDefinition();
        $changes = [];

        foreach (PackageMilestone::DATE_FIELDS as $field) {
            $old = $definition->field($field)?->storable($milestone->getRawOriginal($field));

            if ($old !== null) {
                $changes[$field] = [$old, null];
            }
        }

        $this->auditLog->withoutRecording(fn () => $milestone->delete());
        $this->auditLog->record($definition, 'updated', $milestone->id, $changes, $definition->contextOf($milestone), $definition->labelOf($milestone));
    }
}
