<?php

namespace App\Modules\Sourcing\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Sourcing\Enums\QuoteStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * No include_archived: the package page keeps archived suppliers, marked, and so does this list.
 */
class ListPackageSuppliersRequest extends CursorPagedRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'package_id' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::enum(QuoteStatus::class)],
            'updated_since' => $this->updatedSinceRules(),
            ...$this->pagingRules(),
        ];
    }
}
