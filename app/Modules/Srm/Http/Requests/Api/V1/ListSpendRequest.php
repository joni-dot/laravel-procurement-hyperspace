<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Srm\Suppliers\SpendFields;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ListSpendRequest extends CursorPagedRequest
{
    /** A fixed end, so a system a year ahead of the server is never refused. */
    public const int LAST_YEAR = 2100;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'year' => ['nullable', 'integer', 'between:'.SpendFields::FIRST_YEAR.','.self::LAST_YEAR],
            'updated_since' => $this->updatedSinceRules(),
            'include_archived' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            ...$this->pagingRules(),
        ];
    }
}
