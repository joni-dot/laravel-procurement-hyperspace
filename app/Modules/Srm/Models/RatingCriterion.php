<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Srm\Database\Factories\RatingCriterionFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A retired criterion is no longer used for new ratings, but keeps its place in old ones.
 *
 * @property int $id
 * @property string $name
 * @property int $weight
 * @property CarbonImmutable|null $retired_at
 */
#[Fillable(['name'])]
#[UseFactory(RatingCriterionFactory::class)]
class RatingCriterion extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    public const int MAX_TOTAL_WEIGHT = 100;

    /** @use HasFactory<RatingCriterionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retired_at' => 'datetime',
        ];
    }

    /**
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.rating_criterion', __('Rating criterion'))
            ->text('name', __('Name'))
            ->number('weight', __('Weight'))
            ->dateTime('retired_at', __('Retired'))
            ->stateColumn('retired_at', 'retired', 'restored')
            ->event('retired', __('Retired'))
            ->label(fn (self $criterion) => $criterion->name);
    }

    /**
     * @return HasMany<RatingScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(RatingScore::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inUse(Builder $query): void
    {
        $query->whereNull('retired_at');
    }
}
