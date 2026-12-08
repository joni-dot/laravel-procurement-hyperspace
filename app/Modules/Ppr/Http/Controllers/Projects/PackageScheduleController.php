<?php

namespace App\Modules\Ppr\Http\Controllers\Projects;

use App\Forms\FormVersion;
use App\Http\Controllers\Controller;
use App\Modules\Ppr\Actions\Packages\UpdatePackageMilestones;
use App\Modules\Ppr\Forms\PackageDatesForm;
use App\Modules\Ppr\Http\Presenters\ProjectHeader;
use App\Modules\Ppr\Http\Requests\Packages\UpdatePackageScheduleRequest;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMilestone;
use App\Modules\Ppr\Scheduling\Days;
use App\Modules\Ppr\Scheduling\MilestoneEntries;
use App\Modules\Ppr\Scheduling\MilestoneEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A package's planned, forecast and actual milestone dates and its lead times.
 */
class PackageScheduleController extends Controller
{
    public function edit(Request $request, Project $project, Package $package): Response
    {
        $entries = MilestoneEntries::forProject($project->id, [$package->id])[$package->id] ?? [];
        $empty = new MilestoneEntry;

        return Inertia::render('ppr/projects/packages/Schedule', [
            'project' => ProjectHeader::for($project, $request->user()),
            'package' => ['id' => $package->id, 'number' => $package->number, 'title' => $package->title],
            'milestones' => $project->milestones()
                ->get(['id', 'name', 'is_need_date'])
                ->map(fn (ProjectMilestone $milestone) => $this->editableMilestone($milestone, $entries[$milestone->id] ?? $empty)),
            'formVersion' => FormVersion::of(PackageDatesForm::values($package)),
            'canChangePlannedDates' => $request->user()->can('changePlannedDates', [Package::class, $project]),
            // The same limit the server checks, so the form refuses the same future actual dates.
            'today' => Days::latestToday(),
        ]);
    }

    public function update(UpdatePackageScheduleRequest $request, Project $project, Package $package, UpdatePackageMilestones $updateMilestones): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $package, $updateMilestones): void {
            Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
            FormVersion::ensureCurrent($request->formVersion(), PackageDatesForm::values($package), PackageDatesForm::outdatedMessage());

            $updateMilestones->handle(
                $package,
                $request->milestoneRows(),
                mayChangePlannedDates: $request->user()->can('changePlannedDates', [Package::class, $project]),
            );
        });
        CheckProjectRisks::dispatch($project->id, $request->user()->id, savedPackageIds: [$package->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Dates saved.')]);

        return to_route('projects.packages.show', [$project, $package]);
    }

    /**
     * @return array{id: int, name: string, isNeedDate: bool, plannedDate: string|null, forecastDate: string|null, actualDate: string|null, leadDays: int|null}
     */
    private function editableMilestone(ProjectMilestone $milestone, MilestoneEntry $entry): array
    {
        return [
            'id' => $milestone->id,
            'name' => $milestone->name,
            'isNeedDate' => $milestone->is_need_date,
            'plannedDate' => $entry->planned,
            'forecastDate' => $entry->forecast,
            'actualDate' => $entry->actual,
            'leadDays' => $entry->leadDays,
        ];
    }
}
