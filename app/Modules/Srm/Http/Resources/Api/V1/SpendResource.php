<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident. The amount is money, so it
 * leaves as the exact decimal string the database holds, never as a float.
 *
 * @property SupplierSpend $resource
 */
class SpendResource extends JsonResource
{
    public const array COLUMNS = ['id', 'supplier_id', 'year', 'amount', 'currency_code', 'created_at', 'updated_at'];

    /**
     * The columns and relations toArray() reads, and nothing else.
     *
     * @param  Builder<SupplierSpend>  $spend
     */
    public static function selectWhatItShows(Builder $spend): void
    {
        $spend->select(self::COLUMNS)->with('supplier:'.SupplierSummary::COLUMNS);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $spend = $this->resource;

        return [
            'id' => $spend->id,
            'supplier' => SupplierSummary::of($spend->supplier),
            'year' => $spend->year,
            'amount' => $spend->amount,
            'currency_code' => $spend->currency_code->value,
            'created_at' => $spend->created_at?->toIso8601String(),
            'updated_at' => $spend->updated_at?->toIso8601String(),
        ];
    }
}
