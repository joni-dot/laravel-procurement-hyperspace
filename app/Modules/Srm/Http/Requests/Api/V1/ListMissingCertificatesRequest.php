<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class ListMissingCertificatesRequest extends CursorPagedRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'certificate_type_id' => ['nullable', 'integer', 'min:1'],
            ...$this->pagingRules(),
        ];
    }
}
