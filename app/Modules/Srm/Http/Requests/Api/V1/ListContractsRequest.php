<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Srm\Enums\ContractStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ListContractsRequest extends CursorPagedRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer'],
            'contract_type_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(ContractStatus::class)],
            'action_by_before' => ['nullable', ...$this->dateRules()],
            'include_archived' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            'updated_since' => $this->updatedSinceRules(),
            ...$this->pagingRules(),
        ];
    }
}
