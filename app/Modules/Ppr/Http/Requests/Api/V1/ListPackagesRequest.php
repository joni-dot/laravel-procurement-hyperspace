<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Packages\PackageApiFields;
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
            // Sent empty by mistake, it would otherwise find every package, and the system would change the wrong one.
            'external_reference' => ['filled', 'string', 'max:'.PackageApiFields::MAX_REFERENCE_LENGTH],
            ...$this->pagingRules(),
        ];
    }
}
