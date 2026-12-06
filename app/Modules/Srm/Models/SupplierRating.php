<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Models\User;
use App\Modules\Srm\Database\Factories\SupplierRatingFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $supplier_id
 * @property int|null $rated_by_user_id
 * @property CarbonImmutable $rated_on
 * @property string $overall_score
 * @property string|null $comment
 * @property-read Supplier $supplier
 */
#[UseFactory(SupplierRatingFactory::class)]
class SupplierRating extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<SupplierRatingFactory> */
    use HasFactory;

    public const int OVERDUE_AFTER_MONTHS = 12;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rated_on' => 'date',
            'overall_score' => 'decimal:2',
        ];
    }

    /**
     * The scores are recorded by SaveRating as a list ("Quality: 4"). The overall score is worked out from them
     * (RecalculateOverallScores), and who rated is the entry's own actor.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.supplier_rating', __('Rating'))
            ->date('rated_on', __('Rating date'))
            ->list('scores', __('Scores'))
            ->private('comment', __('Comment'))
            ->ignore(['supplier_id', 'rated_by_user_id', 'overall_score'])
            ->context(fn (self $rating) => ['supplier_id' => $rating->supplier_id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function ratedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by_user_id');
    }

    /**
     * @return HasMany<RatingScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(RatingScore::class);
    }
}
