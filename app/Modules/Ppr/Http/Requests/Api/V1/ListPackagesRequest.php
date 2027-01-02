<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Packages\PackageApiFields;
use App\Modules\Ppr\Risk\PackageRisk;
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
            'updated_since' => $this->updatedSinceRules(),
            // Sent empty by mistake, these would otherwise find every package, and the system would change the wrong ones.
            'category_id' => ['filled', 'integer', 'min:1'],
            'overdue' => ['filled', Rule::in(['0', '1', 'true', 'false'])],
            'at_risk' => ['filled', Rule::in(['0', '1', 'true', 'false'])],
            'external_reference' => ['filled', 'string', 'max:'.PackageApiFields::MAX_REFERENCE_LENGTH],
            ...$this->pagingRules(),
        ];
    }

    public function filtersByRisk(): bool
    {
        return $this->has('overdue') || $this->has('at_risk');
    }

    /**
     * Whether a package with this risk passes the "overdue" and "at_risk" filters. Each is yes, no or not sent.
     */
    public function findsRisk(PackageRisk $risk): bool
    {
        return (! $this->has('overdue') || $this->boolean('overdue') === $risk->isOverdue())
            && (! $this->has('at_risk') || $this->boolean('at_risk') === $risk->isAtRisk());
    }
}
