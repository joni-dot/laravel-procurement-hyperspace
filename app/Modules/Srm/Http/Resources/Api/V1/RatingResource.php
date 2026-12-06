<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\RatingScore;
use App\Modules\Srm\Models\SupplierRating;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident. The comment written
 * with a rating and who rated stay inside the app, and are not even read from the database.
 *
 * @property SupplierRating $resource
 */
class RatingResource extends JsonResource
{
    public const array COLUMNS = ['id', 'supplier_id', 'rated_on', 'overall_score', 'created_at', 'updated_at'];

    /**
     * The columns and relations toArray() reads, and nothing else. The scores of a whole page come in one query.
     *
     * @param  Builder<SupplierRating>  $ratings
     */
    public static function selectWhatItShows(Builder $ratings): void
    {
        $ratings->select(self::COLUMNS)->with([
            'supplier:'.SupplierSummary::COLUMNS,
            'scores' => fn (HasMany $scores) => $scores->select(['supplier_rating_id', 'rating_criterion_id', 'score'])->orderBy('rating_criterion_id'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rating = $this->resource;

        return [
            'id' => $rating->id,
            'supplier' => SupplierSummary::of($rating->supplier),
            'rated_on' => $rating->rated_on->toDateString(),
            // The score stored by RecalculateOverallScores, never worked out again here.
            'overall_score' => (float) $rating->overall_score,
            'scores' => $rating->scores->map(fn (RatingScore $score) => [
                'rating_criterion_id' => $score->rating_criterion_id,
                'score' => $score->score,
            ])->all(),
            'created_at' => $rating->created_at?->toIso8601String(),
            'updated_at' => $rating->updated_at?->toIso8601String(),
        ];
    }
}
