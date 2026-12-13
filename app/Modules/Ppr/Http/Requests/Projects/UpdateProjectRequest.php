<?php

namespace App\Modules\Ppr\Http\Requests\Projects;

use App\Modules\Ppr\Concerns\ProjectValidationRules;
use App\Modules\Ppr\Concerns\RiskWarningRules;
use App\Modules\Ppr\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    use ProjectValidationRules, RiskWarningRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Project $project */
        $project = $this->route('project');

        return [
            ...$this->projectDetailRules($project->id),
            ...$this->riskWarningRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->projectDetailAttributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...$this->projectDetailMessages(), ...$this->riskWarningMessages()];
    }

    protected function prepareForValidation(): void
    {
        $this->acceptRiskWarningDays();
    }
}
