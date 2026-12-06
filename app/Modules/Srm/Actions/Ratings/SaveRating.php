<?php

namespace App\Modules\Srm\Actions\Ratings;

use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SaveRating
{
    public function __construct(
        private readonly RecalculateOverallScores $recalculateOverallScores,
        private readonly AuditLog $auditLog,
    ) {}

    /**
     * Holds a shared lock on the criteria, so their weights cannot change until this rating is saved.
     *
     * @param  array<int, int>  $scoresByCriterionId
     */
    public function handle(Supplier $supplier, User $ratedBy, string $ratedOn, ?string $comment, array $scoresByCriterionId): SupplierRating
    {
        return DB::transaction(function () use ($supplier, $ratedBy, $ratedOn, $comment, $scoresByCriterionId) {
            $criterionNames = RatingCriterion::query()->whereKey(array_keys($scoresByCriterionId))->orderBy('id')->sharedLock()->pluck('name', 'id');

            $rating = new SupplierRating;
            $rating->supplier_id = $supplier->id;
            $rating->rated_by_user_id = $ratedBy->id;
            $rating->rated_on = CarbonImmutable::parse($ratedOn);
            $rating->comment = $comment;
            $rating->overall_score = '0.00';

            // The scores are part of the rating: its audit entry lists them, such as "Quality: 4".
            $scores = array_map(fn (int $criterionId, int $score) => "{$criterionNames[$criterionId]}: {$score}", array_keys($scoresByCriterionId), $scoresByCriterionId);

            $this->auditLog->withListChanges($rating, ['scores' => [[], $scores]], function () use ($rating, $scoresByCriterionId) {
                $rating->save();

                foreach ($scoresByCriterionId as $criterionId => $score) {
                    $rating->scores()->create(['rating_criterion_id' => $criterionId, 'score' => $score]);
                }
            });

            $this->recalculateOverallScores->handle($rating);

            return $rating->refresh();
        });
    }
}
