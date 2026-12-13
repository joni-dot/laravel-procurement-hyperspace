<?php

namespace App\Modules\Srm\Http\Requests\Admin;

use App\Concerns\AcceptsWholeNumbers;
use App\Modules\Srm\Models\RatingCriterion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;

class RatingWeightsRequest extends FormRequest
{
    use AcceptsWholeNumbers;

    /** @var Collection<int, string>|null the names of every criterion, by id, read once */
    private ?Collection $criteria = null;

    /**
     * Every criterion must get a weight, including retired ones, because old ratings still use them.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $criterionIds = $this->criteria()->keys();

        $rules = [
            'weights' => ['required', 'array', 'required_array_keys:'.$criterionIds->implode(',')],
        ];

        foreach ($criterionIds as $criterionId) {
            $rules["weights.{$criterionId}"] = ['required', 'integer', 'between:0,100'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'weights' => __('weights'),
            'weights.*' => __('weight'),
        ];
    }

    /**
     * Each weight's box is read out as "Weight of" its criterion.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = ['weights.required_array_keys' => __('Give every criterion a weight.')];

        foreach ($this->criteria() as $id => $name) {
            $messages = [...$messages, ...$this->wholeNumberMessages("weights.{$id}", __('Weight of :name', ['name' => $name]), 0, 100)];
        }

        return $messages;
    }

    protected function prepareForValidation(): void
    {
        $this->acceptWholeNumbers('weights.*');
    }

    /**
     * Only existing criteria count; anything else in the request is ignored.
     *
     * @return array<int, int>
     */
    public function weightsByCriterionId(): array
    {
        $weights = [];

        foreach ($this->criteria()->keys() as $criterionId) {
            $weights[$criterionId] = (int) $this->validated("weights.{$criterionId}");
        }

        return $weights;
    }

    /**
     * @return Collection<int, string>
     */
    private function criteria(): Collection
    {
        return $this->criteria ??= RatingCriterion::query()->pluck('name', 'id');
    }
}
