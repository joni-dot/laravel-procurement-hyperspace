<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Ppr\Enums\PackageStatus;
use Illuminate\Validation\Rule;

class ListPackagesRequest extends CursorPagedRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(PackageStatus::class)],
            ...$this->pagingRules(),
        ];
    }
}
