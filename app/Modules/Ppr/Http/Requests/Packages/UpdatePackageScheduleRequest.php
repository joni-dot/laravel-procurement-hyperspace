<?php

namespace App\Modules\Ppr\Http\Requests\Packages;

use App\Concerns\AcceptsWholeNumbers;
use App\Concerns\ShortensLongLists;
use App\Forms\FormVersion;
use App\Forms\ReportsOutdatedFormFirst;
use App\Modules\Ppr\Forms\PackageDatesForm;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Scheduling\Days;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePackageScheduleRequest extends FormRequest
{
    use AcceptsWholeNumbers, ReportsOutdatedFormFirst, ShortensLongLists;

    private const int MAX_LEAD_DAYS = 3650;

    /**
     * The project's milestone names by id, in order, read once for the whole request.
     *
     * @var array<int, string>|null
     */
    private ?array $projectMilestones = null;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $milestoneIds = $this->projectMilestoneIds();
        $dateRules = ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

        return [
            // Milestones left out keep their dates.
            'milestones' => ['present', 'list', 'max:'.count($milestoneIds)],
            'milestones.*' => ['array:id,planned_date,forecast_date,actual_date,lead_days'],
            // Checked against the ids read above, so the rows cost no query each.
            'milestones.*.id' => ['required', 'integer', 'distinct', Rule::in($milestoneIds)],
            'milestones.*.planned_date' => $dateRules,
            'milestones.*.forecast_date' => $dateRules,
            'milestones.*.actual_date' => [...$dateRules, 'before_or_equal:'.Days::latestToday()],
            'milestones.*.lead_days' => ['present', 'nullable', 'integer', 'between:0,'.self::MAX_LEAD_DAYS],
            FormVersion::FIELD => FormVersion::RULES,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $dateRange = __('Enter a date between the years 2000 and 2100.');

        return [
            'milestones.max' => __('Each milestone can be saved only once.'),
            'milestones.*.id.distinct' => __('Each milestone can be saved only once.'),
            'milestones.*.id.in' => __('This milestone is not part of the project.'),
            // Before the general date messages, because the first matching message is used.
            'milestones.*.actual_date.before_or_equal' => __('An actual date can’t be in the future.'),
            'milestones.*.*.date_format' => $dateRange,
            'milestones.*.*.after_or_equal' => $dateRange,
            'milestones.*.*.before_or_equal' => $dateRange,
            // Each row's own messages come before the general ones, because the first matching message is used.
            ...$this->leadTimeMessages(),
            'milestones.*.lead_days.integer' => __('Enter the lead time as whole days.'),
            'milestones.*.lead_days.between' => __('Enter a lead time between 0 and :max days.', ['max' => number_format(self::MAX_LEAD_DAYS)]),
            ...FormVersion::messages(PackageDatesForm::outdatedMessage()),
        ];
    }

    /**
     * Each row's lead time message names its milestone: on a phone the table scrolls sideways to the field,
     * leaving the milestone's name out of view. A row whose milestone isn't in the project gets the general message.
     *
     * @return array<string, string>
     */
    private function leadTimeMessages(): array
    {
        $rows = $this->input('milestones');
        $messages = [];

        foreach (is_array($rows) ? $rows : [] as $index => $row) {
            $name = is_array($row) && is_scalar($row['id'] ?? null) ? ($this->projectMilestones()[(int) $row['id']] ?? null) : null;

            if ($name !== null) {
                $messages["milestones.{$index}.lead_days.integer"] = __(':milestone: enter the lead time as whole days.', ['milestone' => $name]);
                $messages["milestones.{$index}.lead_days.between"] = __(':milestone: enter a lead time between 0 and :max days.', [
                    'milestone' => $name,
                    'max' => number_format(self::MAX_LEAD_DAYS),
                ]);
            }
        }

        return $messages;
    }

    protected function prepareForValidation(): void
    {
        $this->shortenLongLists(['milestones' => count($this->projectMilestoneIds())]);

        // Dates arrive as text; a number would reach the date checks as something they can't read.
        $milestones = $this->input('milestones');

        if (is_array($milestones)) {
            $this->merge(['milestones' => array_map(fn (mixed $milestone) => is_array($milestone)
                ? array_map(fn (mixed $value) => is_int($value) || is_float($value) ? (string) $value : $value, $milestone)
                : $milestone, $milestones)]);
        }

        $this->acceptWholeNumbers('milestones.*.lead_days');
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->keepSetPlannedDates($validator)];
    }

    /**
     * The validated rows, ready to save.
     *
     * @return list<array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}>
     */
    public function milestoneRows(): array
    {
        $firstMilestoneId = $this->projectMilestoneIds()[0] ?? null;

        return array_values(array_map(fn (array $row) => [
            'id' => (int) $row['id'],
            'planned_date' => self::dateOrNull($row['planned_date']),
            'forecast_date' => self::dateOrNull($row['forecast_date']),
            'actual_date' => self::dateOrNull($row['actual_date']),
            // Lead time counts from the previous milestone, so the first one has none. Ignored rather than
            // refused: after the project manager reorders the list, a stored value may land on the first row.
            'lead_days' => (int) $row['id'] === $firstMilestoneId || $row['lead_days'] === null ? null : (int) $row['lead_days'],
        ], $this->validated('milestones')));
    }

    /**
     * A validated date field holds a "YYYY-MM-DD" string or nothing.
     */
    private static function dateOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * Anyone who may update the package can fill in a missing planned date, but only project managers
     * and admins may move or clear one that is set (see PackagePolicy::changePlannedDates).
     */
    private function keepSetPlannedDates(Validator $validator): void
    {
        $rows = $this->input('milestones');

        if (! is_array($rows) || $this->user()->can('changePlannedDates', [Package::class, $this->project()])) {
            return;
        }

        $setDates = $this->package()->milestones()->whereNotNull('planned_date')->toBase()->pluck('planned_date', 'project_milestone_id');

        foreach ($rows as $index => $row) {
            if (! is_array($row) || ! is_scalar($row['id'] ?? null)) {
                continue;
            }

            $setDate = $setDates[(int) $row['id']] ?? null;

            if ($setDate !== null && ($row['planned_date'] ?? null) !== $setDate) {
                $validator->errors()->add("milestones.{$index}.planned_date", __('Only a project manager can change a planned date once it is set.'));
            }
        }
    }

    /**
     * @return list<int>
     */
    private function projectMilestoneIds(): array
    {
        return array_keys($this->projectMilestones());
    }

    /**
     * @return array<int, string>
     */
    private function projectMilestones(): array
    {
        return $this->projectMilestones ??= $this->project()->milestones()->pluck('name', 'id')->all();
    }

    private function project(): Project
    {
        /** @var Project */
        return $this->route('project');
    }

    private function package(): Package
    {
        /** @var Package */
        return $this->route('package');
    }

    /**
     * The version of the Edit dates form this save comes from (App\Forms\FormVersion).
     */
    public function formVersion(): string
    {
        return $this->string(FormVersion::FIELD)->value();
    }

    protected function currentFormValues(): ?array
    {
        /** @var Package $package */
        $package = $this->route('package');

        return PackageDatesForm::values($package);
    }

    protected function outdatedFormMessage(): string
    {
        return PackageDatesForm::outdatedMessage();
    }
}
