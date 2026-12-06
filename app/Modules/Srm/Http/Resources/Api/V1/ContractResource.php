<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\Contract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident. Contracts are restricted
 * data: the value, its currency and period, notes, the owner, documents, comments and reminders stay inside
 * the app, and are not even read from the database.
 *
 * @property Contract $resource
 */
class ContractResource extends JsonResource
{
    public const array COLUMNS = [
        'id', 'supplier_id', 'title', 'contract_number', 'contract_type_id', 'status', 'starts_on', 'ends_on',
        'auto_renews', 'renewal_term_months', 'notice_period_days', 'action_by', 'created_at', 'updated_at',
    ];

    /**
     * The columns and relations toArray() reads, and nothing else.
     *
     * @param  Builder<Contract>  $contracts
     */
    public static function selectWhatItShows(Builder $contracts): void
    {
        $contracts->select(self::COLUMNS)->with(['supplier:'.SupplierSummary::COLUMNS, 'type:id,name']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $contract = $this->resource;

        return [
            'id' => $contract->id,
            'supplier' => SupplierSummary::of($contract->supplier),
            'title' => $contract->title,
            'contract_number' => $contract->contract_number,
            'contract_type' => ['id' => $contract->type->id, 'name' => $contract->type->name],
            'status' => $contract->status->value,
            'starts_on' => $contract->starts_on?->toDateString(),
            'ends_on' => $contract->ends_on?->toDateString(),
            'auto_renews' => $contract->auto_renews,
            'renewal_term_months' => $contract->renewal_term_months,
            'notice_period_days' => $contract->notice_period_days,
            'action_by' => $contract->action_by?->toDateString(),
            'health' => $contract->health()->value,
            'created_at' => $contract->created_at?->toIso8601String(),
            'updated_at' => $contract->updated_at?->toIso8601String(),
        ];
    }
}
