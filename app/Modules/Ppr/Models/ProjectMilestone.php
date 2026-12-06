<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Ppr\Database\Factories\ProjectMilestoneFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A step every package of a project goes through, such as "Order placed". Each project has its own list.
 *
 * @property int $id
 * @property int $project_id
 * @property string $name
 * @property int $position
 * @property bool $is_need_date
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(ProjectMilestoneFactory::class)]
class ProjectMilestone extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<ProjectMilestoneFactory> */
    use BelongsToCompany, HasFactory;

    protected $fillable = ['name', 'position', 'is_need_date'];

    protected $attributes = [
        'is_need_date' => false,
    ];

    protected function casts(): array
    {
        return [
            'is_need_date' => 'boolean',
        ];
    }

    /**
     * The position is the list's order, which moving one milestone renumbers for many: MoveProjectMilestone
     * records the move itself ("Moved up") instead.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'ppr.project_milestone', __('Milestone'))
            ->text('name', __('Name'))
            ->boolean('is_need_date', __('Need date'))
            ->ignore(['project_id', 'position'])
            ->event('moved_up', __('Moved up'))
            ->event('moved_down', __('Moved down'))
            ->label(fn (self $milestone) => $milestone->name)
            ->context(fn (self $milestone) => ['project_id' => $milestone->project_id]);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<PackageMilestone, $this>
     */
    public function packageMilestones(): HasMany
    {
        return $this->hasMany(PackageMilestone::class);
    }
}
