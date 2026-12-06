<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;

class ListProjectsRequest extends CursorPagedRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return $this->pagingRules();
    }
}
