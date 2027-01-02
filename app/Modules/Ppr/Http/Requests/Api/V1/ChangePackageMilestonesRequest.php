<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Concerns\ShortensLongLists;
use App\Modules\Ppr\Packages\MilestoneApiFields;

/**
 * Milestone dates and lead times another system sends for one package.
 */
class ChangePackageMilestonesRequest extends PackageWriteRequest
{
    use ShortensLongLists;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return MilestoneApiFields::rules('milestones', array_values($this->projectIfKnown()?->milestones()->pluck('id')->all() ?? []));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return MilestoneApiFields::messages('milestones');
    }

    /**
     * @return list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>
     */
    public function changes(): array
    {
        return MilestoneApiFields::changes($this->validated('milestones') ?? []);
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->shortenLongLists(['milestones' => MilestoneApiFields::MAX_ROWS]);
    }

    protected function writableFields(): array
    {
        return ['milestones'];
    }
}
