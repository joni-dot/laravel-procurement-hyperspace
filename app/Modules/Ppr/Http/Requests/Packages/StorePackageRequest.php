<?php

namespace App\Modules\Ppr\Http\Requests\Packages;

use App\Modules\Ppr\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePackageRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $project = $this->project();

        return [
            'title' => ['required', 'string', 'max:200'],
            'parent_id' => ['nullable', 'integer', Rule::exists('packages', 'id')->where('project_id', $project->id)],
            'category_id' => [
                // A top-level package's number can include its category code, so it must have one.
                Rule::requiredIf($project->number_includes_category && $this->input('parent_id') === null),
                'nullable',
                'integer',
                Rule::exists('project_categories', 'id')->where('project_id', $project->id),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_id.required' => __('Choose a category. It is part of the package number.'),
            // Chosen from the page's list, so a category that is gone was removed after the page was opened.
            'category_id.exists' => __('This category was removed. Choose another one.'),
            'parent_id.exists' => __('This package is not part of the project.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'category_id' => __('category'),
            'parent_id' => __('main package'),
        ];
    }

    private function project(): Project
    {
        /** @var Project */
        return $this->route('project');
    }
}
