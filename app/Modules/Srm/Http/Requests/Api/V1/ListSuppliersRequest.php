<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Srm\Enums\SupplierStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ListSuppliersRequest extends CursorPagedRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(SupplierStatus::class)],
            'include_archived' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            'updated_since' => $this->updatedSinceRules(),
            ...$this->pagingRules(),
        ];
    }
}
