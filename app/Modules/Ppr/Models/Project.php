<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Models\ApiClient;
use App\Models\User;
use App\Modules\Ppr\Database\Factories\ProjectFactory;
use App\Modules\Ppr\Enums\NumberSeparator;
use App\Modules\Ppr\Numbering\PackageNumberFormat;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property int $risk_amber_days
 * @property int $risk_red_days
 * @property string|null $number_prefix
 * @property bool $number_includes_project_code
 * @property bool $number_includes_category
 * @property NumberSeparator $number_separator
 * @property int $number_padding
 * @property int $number_start
 * @property NumberSeparator $sub_number_separator
 * @property int $sub_number_padding
 * @property int|null $last_package_number
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(ProjectFactory::class)]
class Project extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<ProjectFactory> */
    use BelongsToCompany, HasFactory;

    public const string AUDIT_TYPE = 'ppr.project';

    protected $fillable = ['name', 'code', 'description'];

    protected function casts(): array
    {
        return [
            'number_includes_project_code' => 'boolean',
            'number_includes_category' => 'boolean',
            'number_separator' => NumberSeparator::class,
            'sub_number_separator' => NumberSeparator::class,
        ];
    }

    /**
     * The description is free text, so the log says only that it changed. The highest number given is
     * bookkeeping of AssignPackageNumber: the packages' own numbers are recorded with them.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, self::AUDIT_TYPE, __('Project'))
            ->text('name', __('Name'))
            ->text('code', __('Project code'))
            ->private('description', __('Description'))
            ->number('risk_amber_days', __('Amber below (days of spare time)'))
            ->number('risk_red_days', __('Red below (days of spare time)'))
            ->text('number_prefix', __('Number prefix'))
            ->boolean('number_includes_project_code', __('Number includes the project code'))
            ->boolean('number_includes_category', __('Number includes the category code'))
            ->enum('number_separator', __('Separator'), NumberSeparator::class)
            ->number('number_padding', __('Digits'))
            ->number('number_start', __('First number'))
            ->enum('sub_number_separator', __('Sub-package separator'), NumberSeparator::class)
            ->number('sub_number_padding', __('Sub-package digits'))
            ->ignore(['last_package_number'])
            ->label(fn (self $project) => $project->name)
            ->context(fn (self $project) => ['project_id' => $project->id]);
    }

    /**
     * @return HasMany<ProjectMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    /**
     * @return HasMany<ProjectCategory, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(ProjectCategory::class);
    }

    /**
     * In the order every package goes through them.
     *
     * @return HasMany<ProjectMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Each package found through this relation already knows its project, so checking
     * permissions on it doesn't load the project again.
     *
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class)->chaperone('project');
    }

    /**
     * The running number the next top-level package gets. Numbers already given are never
     * given again, even if the first number was lowered after packages were added.
     * The numbering preview uses the same rule: nextRunningNumber() in resources/js/lib/packageNumber.ts.
     */
    public function nextRunningNumber(): int
    {
        return max($this->number_start, ($this->last_package_number ?? 0) + 1);
    }

    public function numberFormat(): PackageNumberFormat
    {
        return new PackageNumberFormat($this);
    }

    /**
     * Admins see every project; everyone else only the projects they are a member of.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $query->whereExists(fn ($membership) => $membership
            ->selectRaw('1')
            ->from('project_members')
            ->whereColumn('project_members.project_id', 'projects.id')
            ->where('project_members.user_id', $user->id));
    }

    /**
     * The projects an admin picked for this API client (ProjectApiAccess). A client has no project role:
     * it reads only these, whatever else is in the company.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function readableByApiClient(Builder $query, ApiClient $client): void
    {
        $query->whereExists(fn ($pick) => $pick
            ->selectRaw('1')
            ->from('api_client_projects')
            ->whereColumn('api_client_projects.project_id', 'projects.id')
            ->where('api_client_projects.api_client_id', $client->id));
    }
}
