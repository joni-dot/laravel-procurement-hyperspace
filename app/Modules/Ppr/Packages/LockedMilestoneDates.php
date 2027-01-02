<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\ProjectMilestone;
use App\Modules\Ppr\Scheduling\MilestoneEntry;
use Illuminate\Support\Collection;

/**
 * The milestone dates of packages another system changes, read once for all of them: two queries, however many.
 *
 * Read inside the save's transaction, after the packages are locked. The project's milestones are locked too, so
 * nobody removes one before its dates are saved.
 */
final readonly class LockedMilestoneDates
{
    /**
     * @param  Collection<int, ProjectMilestone>  $projectMilestones  in order, per id
     * @param  array<int, array<int, PackageMilestone>>  $filledIn  per package id, per project milestone id
     */
    private function __construct(
        public Collection $projectMilestones,
        private array $filledIn,
    ) {}

    /**
     * @param  list<int>  $packageIds  packages of the project, locked
     */
    public static function of(int $projectId, array $packageIds): self
    {
        $projectMilestones = ProjectMilestone::query()
            ->where('project_id', $projectId)
            ->orderBy('position')->orderBy('id')
            ->sharedLock()
            ->get(['id', 'name'])
            ->keyBy('id')->toBase();
        $filledIn = [];

        foreach (PackageMilestone::query()->whereIn('package_id', $packageIds)->get() as $row) {
            $filledIn[$row->package_id][$row->project_milestone_id] = $row;
        }

        return new self($projectMilestones, $filledIn);
    }

    /**
     * @return Collection<int, PackageMilestone> per project milestone id, only those with something filled in
     */
    public function filledIn(int $packageId): Collection
    {
        return new Collection($this->filledIn[$packageId] ?? []);
    }

    public function entry(int $packageId, int $milestoneId): MilestoneEntry
    {
        $row = $this->filledIn[$packageId][$milestoneId] ?? null;

        return $row === null ? new MilestoneEntry : new MilestoneEntry(
            $row->planned_date?->toDateString(),
            $row->forecast_date?->toDateString(),
            $row->actual_date?->toDateString(),
            $row->lead_days,
        );
    }
}
