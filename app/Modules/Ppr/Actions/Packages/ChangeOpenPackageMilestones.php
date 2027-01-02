<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Scheduling\MilestoneEntries;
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
        private readonly LockOpenPackage $lockOpenPackage,
        private readonly UpdatePackageMilestones $updatePackageMilestones,
    ) {}

    /**
     * @param  list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>  $changes  only the fields sent, checked
     * @param  string  $field  where the changes are in the request, for the messages
     * @return bool whether anything changed
     *
     * @throws ValidationException when a change moves or clears a planned date
     */
    public function handle(Package $package, array $changes, string $field = 'milestones'): bool
    {
        return DB::transaction(function () use ($package, $changes, $field): bool {
            $package = $this->lockOpenPackage->handle($package);
            $entries = MilestoneEntries::forProject($package->project_id, [$package->id])[$package->id] ?? [];
            $rows = [];
            $movedPlannedDates = [];

            foreach ($changes as $index => $change) {
                $entry = $entries[$change['milestone_id']] ?? new MilestoneEntry;
                $row = $this->withChange($entry, $change);

                if ($entry->planned !== null && $row['planned_date'] !== $entry->planned) {
                    $movedPlannedDates["{$field}.{$index}.planned_date"] = __('A planned date that is set can be changed only in the app, by a project manager.');
                }

                if ($row !== $this->withChange($entry, ['milestone_id' => $change['milestone_id']])) {
                    $rows[] = $row;
                }
            }

            if ($movedPlannedDates !== []) {
                throw ValidationException::withMessages($movedPlannedDates);
            }

            if ($rows === []) {
                return false;
            }

            $this->updatePackageMilestones->handle($package, $rows, mayChangePlannedDates: false);

            return true;
        });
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
