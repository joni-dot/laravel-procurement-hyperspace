<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Concerns\ShortensLongLists;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Packages\MilestoneApiFields;
use App\Modules\Ppr\Packages\PackageApiFields;
use App\Modules\Ppr\Packages\PackageRowLookups;
use App\Rules\KnownId;
use App\Rules\NotBoolean;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator as Validators;
use Illuminate\Validation\Validator;

/**
 * Many packages another system changes at once: for each its id, the fields ChangePackageRequest takes and the dates
 * ChangePackageMilestonesRequest takes. Each row is checked as those requests check their body, by the same rules
 * and with the same messages; what the rules look up is read once for all rows.
 */
class ChangePackagesRequest extends PackageWriteRequest
{
    use ShortensLongLists;

    public const int MAX_PACKAGES = 100;

    /** All packages together. Checking and saving a row takes about 5 ms, so a full request stays near 2 seconds. */
    public const int MAX_MILESTONE_ROWS = 300;

    /** @var Collection<int, Package> per id, the packages of the project that were named */
    private Collection $packages;

    /** @var list<array{id: int, fields: array<string, mixed>, milestones: list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>}> */
    private array $rows = [];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Empty only when the rules are read without a request, to list the fields.
        $knownIds = isset($this->packages) ? array_values($this->packages->keys()->all()) : [];

        return [
            'packages' => ['sometimes', 'array', 'list', 'max:'.self::MAX_PACKAGES],
            'packages.*' => ['array'],
            'packages.*.id' => ['bail', 'required', new NotBoolean, 'integer', 'distinct', new KnownId($knownIds, __('This package is not part of the project.'))],
            // Strict, or "10" and "1e1" would count as the same.
            'packages.*.external_reference' => ['nullable', 'distinct:strict'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'packages.*.id.distinct' => __('Each package can be sent only once.'),
            'packages.*.external_reference.distinct' => __('Each reference can be sent only once.'),
        ];
    }

    /**
     * Only what the rules above read: the rest of each row is checked in checkRows(), and the validator would spell
     * out everything in it.
     */
    public function validationData(): array
    {
        $packages = $this->body()['packages'] ?? null;

        return is_array($packages) ? ['packages' => array_map(
            fn (mixed $row) => is_array($row) ? array_map(MilestoneApiFields::firstOfList(...), Arr::only($row, ['id', 'external_reference'])) : $row,
            $packages,
        )] : Arr::only($this->body(), 'packages');
    }

    public function after(): array
    {
        return [...parent::after(), $this->checkRows(...)];
    }

    /**
     * In the order sent, each with only the fields sent, checked.
     *
     * @return list<array{id: int, fields: array<string, mixed>, milestones: list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>}>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->shortenLongLists(['packages' => self::MAX_PACKAGES]);
        $this->shortenLongLists(array_fill_keys(
            array_map(fn (int|string $index) => "packages.{$index}.milestones", array_keys($this->sentRows())),
            MilestoneApiFields::MAX_ROWS,
        ));
        $this->packages = $this->project()->packages()
            ->whereKey(array_filter(array_map($this->idOf(...), $this->sentRows())))
            ->get(['id', 'parent_id', 'category_id'])
            ->keyBy('id')->toBase();
    }

    protected function writableFields(): array
    {
        return ['packages'];
    }

    /**
     * A validator for each row, not one with "packages.*.milestones.*" rules: Laravel would spell those out for
     * every value, and each row needs rules of its own (only for what was sent, and the package's own reference).
     */
    private function checkRows(Validator $validator): void
    {
        $rows = $this->sentRows();

        if ($rows === [] || $validator->errors()->has('packages')) {
            return;
        }

        if ($this->milestoneRowCount() > self::MAX_MILESTONE_ROWS) {
            $validator->errors()->add('packages', __('Send at most :max rows of milestone dates in one request, all packages together.', ['max' => self::MAX_MILESTONE_ROWS]));

            return;
        }

        $lookups = PackageRowLookups::for($this->project(), array_column($rows, 'external_reference'));
        $milestoneRules = MilestoneApiFields::rules('milestones', array_values($this->project()->milestones()->pluck('id')->all()));
        $messages = [...PackageApiFields::messages(), ...MilestoneApiFields::messages('milestones')];
        $attributes = PackageApiFields::attributes();

        foreach ($rows as $index => $row) {
            $this->refuseOtherKeys($validator, $row, ['id', ...PackageApiFields::WRITABLE, 'milestones'], "packages.{$index}.");
            $package = $this->packages->get($this->idOf($row) ?? 0);

            // Which rules count depends on the package, and its id was refused already.
            if ($package === null) {
                continue;
            }

            $fields = PackageApiFields::tidy(Arr::only($row, PackageApiFields::WRITABLE));
            $milestones = array_map(MilestoneApiFields::withoutJunk(...), Arr::only($row, 'milestones'));
            $rules = [...PackageApiFields::rulesForChange($this->project(), $package, array_keys($fields), $lookups), ...$milestoneRules];
            $rowValidator = Validators::make([...$fields, ...$milestones], $rules, $messages, $attributes);

            if ($rowValidator->fails()) {
                foreach ($rowValidator->errors()->messages() as $field => $fieldMessages) {
                    foreach ($fieldMessages as $message) {
                        $validator->errors()->add("packages.{$index}.{$field}", $message);
                    }
                }

                continue;
            }

            $checked = $rowValidator->validated();
            $this->rows[] = [
                'id' => $package->id,
                'fields' => PackageApiFields::withWholeIds(Arr::except($checked, 'milestones')),
                'milestones' => MilestoneApiFields::changes($checked['milestones'] ?? []),
            ];
        }
    }

    /**
     * The rows that are objects; the rules refuse anything else.
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    private function sentRows(): array
    {
        $rows = $this->body()['packages'] ?? [];

        return is_array($rows) ? array_filter($rows, is_array(...)) : [];
    }

    private function milestoneRowCount(): int
    {
        return array_sum(array_map(fn (array $row) => is_array($row['milestones'] ?? null) ? count($row['milestones']) : 0, $this->sentRows()));
    }

    /**
     * Not checked yet, so anything that can't be an id is none, by the same reading as the "integer" rule.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function idOf(array $row): ?int
    {
        $id = $row['id'] ?? null;

        return is_bool($id) || is_array($id) ? null : filter_var($id, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
    }
}
