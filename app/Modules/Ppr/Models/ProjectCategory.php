<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Ppr\Database\Factories\ProjectCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A group of packages in one project, such as "ELE Electrical". Its code can be part of package numbers.
 *
 * @property int $id
 * @property int $project_id
 * @property string $code
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(ProjectCategoryFactory::class)]
class ProjectCategory extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<ProjectCategoryFactory> */
    use BelongsToCompany, HasFactory;

    protected $fillable = ['code', 'name'];

    /**
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'ppr.project_category', __('Package category'))
            ->text('code', __('Code'))
            ->text('name', __('Name'))
            ->ignore(['project_id'])
            ->label(fn (self $category) => "{$category->code} {$category->name}")
            ->context(fn (self $category) => ['project_id' => $category->project_id]);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'category_id');
    }
}
