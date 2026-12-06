<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ListSpendRequest extends CursorPagedRequest
{
    /** The spend form takes no year before this one. */
    public const int FIRST_YEAR = 2000;

    /** A fixed end, so a system a year ahead of the server is never refused. */
    public const int LAST_YEAR = 2100;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'year' => ['nullable', 'integer', 'between:'.self::FIRST_YEAR.','.self::LAST_YEAR],
            'updated_since' => $this->updatedSinceRules(),
            'include_archived' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            ...$this->pagingRules(),
        ];
    }
}
