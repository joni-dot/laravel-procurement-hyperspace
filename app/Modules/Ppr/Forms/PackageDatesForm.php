<?php

namespace App\Modules\Ppr\Forms;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\ProjectMilestone;
use App\Modules\Ppr\Scheduling\MilestoneEntries;
use App\Modules\Ppr\Scheduling\MilestoneEntry;

/**
 * The values the package's Edit dates form saves, for the check that refuses a save from an outdated form
 * (App\Forms\FormVersion): the project's milestones in their order, as the form's rows, and the stored dates and
 * lead time of each.
 */
final class PackageDatesForm
{
    /**
     * @return array{milestones: array<mixed>, entries: array<int, array{string|null, string|null, string|null, int|null}>}
     */
    public static function values(Package $package): array
    {
        $entries = MilestoneEntries::forProject($package->project_id, [$package->id])[$package->id] ?? [];
        ksort($entries);

        return [
            'milestones' => ProjectMilestone::query()->where('project_id', $package->project_id)
                ->orderBy('position')->orderBy('id')->pluck('id')->all(),
            'entries' => array_map(
                fn (MilestoneEntry $entry) => [$entry->planned, $entry->forecast, $entry->actual, $entry->leadDays],
                $entries,
            ),
        ];
    }

    public static function outdatedMessage(): string
    {
        return __('These dates have changed since this form was opened. Reload the page to see the latest version, then make your changes again.');
    }
}
