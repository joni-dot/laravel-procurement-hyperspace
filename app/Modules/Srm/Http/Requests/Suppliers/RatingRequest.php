<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Concerns\AcceptsWholeNumbers;
use App\Concerns\DateValidationRules;
use App\Modules\Srm\Models\RatingCriterion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;

class RatingRequest extends FormRequest
{
    use AcceptsWholeNumbers, DateValidationRules;

    /** @var Collection<int, string>|null the names of the criteria in use, by id, read once */
    private ?Collection $criteriaInUse = null;

    /**
     * Every criterion in use must get a score, so overall scores stay comparable.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $criterionIds = $this->criteriaInUse()->keys();

        $rules = [
            'rated_on' => ['required', ...$this->dateRules(), 'before_or_equal:today'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'scores' => ['required', 'array', 'min:1', 'required_array_keys:'.$criterionIds->implode(',')],
        ];

        foreach ($criterionIds as $criterionId) {
            $rules["scores.{$criterionId}"] = ['required', 'integer', 'between:1,5'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'rated_on' => __('rating date'),
            'scores' => __('scores'),
            'scores.*' => __('score'),
        ];
    }

    /**
     * Each score is chosen in a list labelled with its criterion's name.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scores.required_array_keys' => __('Choose a score for every criterion.'),
            ...$this->criteriaInUse()
                ->mapWithKeys(fn (string $name, int $id) => ["scores.{$id}" => __('Choose a score for :criterion.', ['criterion' => $name])])
                ->all(),
        ];
    }

    /**
     * Only criteria that are in use count; anything else in the request is ignored.
     *
     * @return array<int, int>
     */
    public function scoresByCriterionId(): array
    {
        $criterionIds = $this->criteriaInUse()->keys()->all();
        $scores = [];

        foreach ($criterionIds as $criterionId) {
            $scores[$criterionId] = (int) $this->validated("scores.{$criterionId}");
        }

        return $scores;
    }

    protected function prepareForValidation(): void
    {
        $this->keepDatesText('rated_on');
        $this->acceptWholeNumbers('scores.*');
    }

    /**
     * @return Collection<int, string>
     */
    private function criteriaInUse(): Collection
    {
        return $this->criteriaInUse ??= RatingCriterion::query()->inUse()->pluck('name', 'id');
    }
}
