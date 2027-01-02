<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Packages\LockedMilestoneDates;
use App\Modules\Ppr\Scheduling\MilestoneEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the milestone dates and lead times another system sent, over those the package has now. Fields it didn't
 * send keep their value. A planned date that is set is the original plan, which only people move
 * (PackagePolicy::changePlannedDates), so a system may only fill in a missing one.
 */
class ChangeOpenPackageMilestones
{
    public function __construct(
        private readonly KeepProjectInPlace $keepProjectInPlace,
        private readonly LockOpenPackage $lockOpenPackage,
        private readonly UpdatePackageMilestones $updatePackageMilestones,
    ) {}

    /**
     * @param  list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>  $changes  only the fields sent, checked
     * @param  string  $field  where the changes are in the request, for the messages
     * @param  LockedMilestoneDates|null  $dates  given when the caller has locked the package and read the dates of it and others
     * @return bool whether anything changed
     *
     * @throws ValidationException when a change moves a planned date, gives the first milestone a lead time, or names a milestone removed after the fields were checked
     */
    public function handle(Package $package, array $changes, string $field = 'milestones', ?LockedMilestoneDates $dates = null): bool
    {
        if ($dates !== null) {
            return $this->save($package, $changes, $field, $dates);
        }

        return DB::transaction(function () use ($package, $changes, $field): bool {
            $this->keepProjectInPlace->handle($package->project_id);
            $package = $this->lockOpenPackage->handle($package);

            return $this->save($package, $changes, $field, LockedMilestoneDates::of($package->project_id, [$package->id]));
        });
    }

    /**
     * @param  list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>  $changes
     */
    private function save(Package $package, array $changes, string $field, LockedMilestoneDates $dates): bool
    {
        $milestoneIds = array_values($dates->projectMilestones->keys()->all());
        $rows = [];
        $refused = [];

        foreach ($changes as $index => $change) {
            $entry = $dates->entry($package->id, $change['milestone_id']);
            $row = $this->withChange($entry, $change);
            $refused += $this->refusals("{$field}.{$index}", $entry, $row, $milestoneIds);

            if ($row !== $this->withChange($entry, ['milestone_id' => $change['milestone_id']])) {
                $rows[] = $row;
            }
        }

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }

        if ($rows === []) {
            return false;
        }

        $this->updatePackageMilestones->handle($package, $rows, mayChangePlannedDates: false, dates: $dates);

        return true;
    }

    /**
     * A value sent back as it is stored is never refused, so a system may send everything it has read: also a lead
     * time left on a milestone that a project manager later moved to the front.
     *
     * @param  array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}  $row
     * @param  list<int>  $milestoneIds
     * @return array<string, string> message by field
     */
    private function refusals(string $field, MilestoneEntry $entry, array $row, array $milestoneIds): array
    {
        if (! in_array($row['id'], $milestoneIds, true)) {
            return ["{$field}.milestone_id" => __('This milestone is not part of the project.')];
        }

        $refused = [];

        if ($entry->planned !== null && $row['planned_date'] !== $entry->planned) {
            $refused["{$field}.planned_date"] = __('A planned date that is set can be changed only in the app, by a project manager.');
        }

        if ($row['id'] === $milestoneIds[0] && $row['lead_days'] !== null && $row['lead_days'] !== $entry->leadDays) {
            $refused["{$field}.lead_days"] = __('The first milestone has no lead time: it counts from the milestone before.');
        }

        return $refused;
    }

    /**
     * @param  array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}  $change
     * @return array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}
     */
    private function withChange(MilestoneEntry $entry, array $change): array
    {
        $fields = [
            'planned_date' => $entry->planned,
            'forecast_date' => $entry->forecast,
            'actual_date' => $entry->actual,
            'lead_days' => $entry->leadDays,
            ...$change,
        ];

        return [
            'id' => $change['milestone_id'],
            'planned_date' => $fields['planned_date'],
            'forecast_date' => $fields['forecast_date'],
            'actual_date' => $fields['actual_date'],
            'lead_days' => $fields['lead_days'],
        ];
    }
}
