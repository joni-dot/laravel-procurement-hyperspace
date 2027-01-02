<?php

namespace App\Modules\Ppr\Http\Resources\Api\V1;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Risk\PackageRisk;
use App\Modules\Ppr\Risk\ProjectRisks;
use App\Modules\Ppr\Risk\RiskReason;
use App\Modules\Ppr\Scheduling\ProjectSchedules;
use App\Modules\Ppr\Scheduling\ScheduledMilestone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Work data only, every field listed on purpose. People (owner, buyer, who flagged it), notes and the reason
 * text of a risk flag stay inside the app; the flag itself is shown as true or false. Dates and risk come
 * from the schedules and risks of the whole project (sub-packages roll up into the packages above them),
 * worked out for one "today".
 *
 * @property Package $resource
 */
class PackageResource extends JsonResource
{
    public const array COLUMNS = [
        'id', 'project_id', 'parent_id', 'number', 'external_reference', 'category_id', 'title', 'description', 'status',
        'purchase_type', 'quantity', 'unit', 'created_at', 'updated_at',
    ];

    public function __construct(Package $package, private readonly ProjectSchedules $schedules, private readonly PackageRisk $risk)
    {
        parent::__construct($package);
    }

    /**
     * The columns and relations toArray() reads. Whether the package is flagged is read as true or false, so
     * the reason never leaves the database.
     *
     * @param  Builder<Package>|HasMany<Package, *>  $packages
     */
    public static function selectWhatItShows(Builder|HasMany $packages): void
    {
        $packages->select(self::COLUMNS)
            ->selectRaw('risk_flag_reason is not null as flagged')
            ->with('category:id,code,name');
    }

    /**
     * One package as the API answers with it, read fresh.
     */
    public static function read(Project $project, int $packageId): self
    {
        $today = now('UTC')->toDateString();
        $package = $project->packages()->tap(self::selectWhatItShows(...))->findOrFail($packageId);
        [$schedules, $risks] = self::workOut($project, $today);

        return (new self($package, $schedules, $risks[$package->id]))->additional(['as_of' => $today]);
    }

    /**
     * Several packages, in the order of the ids, each as the API answers with it alone.
     *
     * @param  list<int>  $packageIds
     * @return array{data: list<self>, as_of: string}
     */
    public static function readMany(Project $project, array $packageIds): array
    {
        $today = now('UTC')->toDateString();

        if ($packageIds === []) {
            return ['data' => [], 'as_of' => $today];
        }

        $packages = $project->packages()->tap(self::selectWhatItShows(...))->findOrFail($packageIds)->keyBy('id');
        [$schedules, $risks] = self::workOut($project, $today);

        return [
            'data' => array_map(fn (int $id) => new self($packages[$id], $schedules, $risks[$id]), $packageIds),
            'as_of' => $today,
        ];
    }

    /**
     * Dates and risk are worked out for every package of the project, however few are returned: a package's
     * expected need date and float roll up from all the packages below it. A constant number of queries.
     *
     * @param  string  $today  "YYYY-MM-DD" in UTC, read once per request
     * @return array{ProjectSchedules, array<int, PackageRisk>}
     */
    public static function workOut(Project $project, string $today): array
    {
        $rows = ProjectRisks::packageRows($project)->get();
        $schedules = ProjectSchedules::for($project, $rows, $today);

        return [$schedules, ProjectRisks::fromRows($project, $rows, $schedules)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $package = $this->resource;
        $schedule = $this->schedules->of($package->id);
        $isFinished = $this->schedules->isFinished($package->id);

        return [
            'id' => $package->id,
            'number' => $package->number,
            'external_reference' => $package->external_reference,
            'parent_id' => $package->parent_id,
            'title' => $package->title,
            'description' => $package->description,
            'category' => $package->category === null ? null : [
                'id' => $package->category->id,
                'code' => $package->category->code,
                'name' => $package->category->name,
            ],
            'status' => $package->status->value,
            'purchase_type' => $package->purchase_type?->value,
            'quantity' => $package->quantity === null ? null : (float) $package->quantity,
            'unit' => $package->unit,
            'flagged' => (bool) $package->getAttribute('flagged'),
            'finished' => $isFinished,
            'risk' => [
                'level' => $this->risk->level->value,
                'reasons' => array_map(fn (RiskReason $reason) => $reason->value, $this->risk->reasons),
            ],
            'need_date' => $schedule->needDate(),
            'expected_need_date' => $schedule->expectedNeedDate(),
            'float_days' => $schedule->float(),
            'expected_need_date_with_sub_packages' => $this->schedules->expectedNeedDateWithSubPackages($package->id),
            'float_days_with_sub_packages' => $this->schedules->floatWithSubPackages($package->id),
            'milestones' => array_map(fn (ScheduledMilestone $milestone) => [
                'milestone_id' => $milestone->milestoneId,
                'planned_date' => $milestone->entry->planned,
                'forecast_date' => $milestone->entry->forecast,
                'actual_date' => $milestone->entry->actual,
                'lead_days' => $milestone->entry->leadDays,
                'expected_date' => $milestone->expected,
                'due_date' => $milestone->due(),
                'latest_date' => $milestone->latest,
                // Finished packages get no reminders and are never at risk, so nothing of theirs is overdue.
                'overdue' => ! $isFinished && $milestone->isOverdue($this->schedules->today),
            ], $schedule->milestones()),
            'created_at' => $package->created_at?->toIso8601String(),
            'updated_at' => $package->updated_at?->toIso8601String(),
        ];
    }
}
