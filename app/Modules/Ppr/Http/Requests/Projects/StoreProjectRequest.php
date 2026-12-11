<?php

namespace App\Modules\Ppr\Http\Requests\Projects;

use App\Modules\Ppr\Concerns\ProjectValidationRules;
use App\Rules\ActiveMember;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    use ProjectValidationRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->projectDetailRules(),
            // Every project starts with a project manager, so someone besides the admins can run it.
            'manager_id' => ['required', 'integer', new ActiveMember],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [...$this->projectDetailAttributes(), 'manager_id' => __('project manager')];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...$this->projectDetailMessages(), 'manager_id.active_member' => __('Choose a person from the list.')];
    }
}
