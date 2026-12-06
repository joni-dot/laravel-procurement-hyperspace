<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ListRatingsRequest extends CursorPagedRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'rated_since' => ['nullable', ...$this->dateRules()],
            'updated_since' => $this->updatedSinceRules(),
            'include_archived' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            ...$this->pagingRules(),
        ];
    }
}
