<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Ppr\Database\Factories\PackageMilestoneFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One package's dates and lead time for one of its project's milestones.
 * A row exists only once something has been filled in.
 *
 * @property int $id
 * @property int $package_id
 * @property int $project_milestone_id
 * @property Carbon|null $planned_date
 * @property Carbon|null $forecast_date
 * @property Carbon|null $actual_date
 * @property int|null $lead_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(PackageMilestoneFactory::class)]
class PackageMilestone extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<PackageMilestoneFactory> */
    use BelongsToCompany, HasFactory;

    /** The columns people fill in, in the order the schedule shows them. */
    public const array DATE_FIELDS = ['planned_date', 'forecast_date', 'actual_date', 'lead_days'];

    protected $fillable = self::DATE_FIELDS;

    /**
     * Named after its project milestone, with the name it had then. Load the package and project milestone
     * before saving many (UpdatePackageMilestones), or each save reads them.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'ppr.package_milestone', __('Milestone dates'))
            ->date('planned_date', __('Planned'))
            ->date('forecast_date', __('Forecast'))
            ->date('actual_date', __('Actual'))
            ->number('lead_days', __('Lead time (days)'))
            ->ignore(['package_id', 'project_milestone_id'])
            ->label(fn (self $milestone) => $milestone->projectMilestone?->name)
            ->context(fn (self $milestone) => ['project_id' => $milestone->package->project_id, 'package_id' => $milestone->package_id]);
    }

    protected function casts(): array
    {
        return [
            'planned_date' => 'date:Y-m-d',
            'forecast_date' => 'date:Y-m-d',
            'actual_date' => 'date:Y-m-d',
        ];
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<ProjectMilestone, $this>
     */
    public function projectMilestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class);
    }

    public function isEmpty(): bool
    {
        return $this->planned_date === null && $this->forecast_date === null
            && $this->actual_date === null && $this->lead_days === null;
    }
}
