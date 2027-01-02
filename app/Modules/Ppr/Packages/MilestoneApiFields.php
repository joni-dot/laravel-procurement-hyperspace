<?php

namespace App\Modules\Ppr\Packages;

use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The milestone dates and lead times another system may send, as a list with one row per milestone. Only the
 * fields a row has are changed.
 */
final class MilestoneApiFields
{
    public const int MAX_ROWS = 100;

    /**
     * @param  string  $list  where the list is in the request
     * @param  list<int>  $milestoneIds  the project's milestones in order
     * @return array<string, list<mixed>>
     */
    public static function rules(string $list, array $milestoneIds): array
    {
        $rules = [
            $list => ['sometimes', 'array', 'list', 'max:'.self::MAX_ROWS],
            "{$list}.*" => ['array:milestone_id,'.implode(',', array_keys(MilestoneDateFields::rules()))],
            // Checked against the ids read before, so the rows cost no query each.
            "{$list}.*.milestone_id" => ['bail', 'required', 'integer', 'distinct', Rule::in($milestoneIds)],
        ];

        foreach (MilestoneDateFields::rules() as $field => $fieldRules) {
            $rules["{$list}.*.{$field}"] = $field === 'lead_days'
                ? ['bail', ...$fieldRules, self::isNotOfTheFirst($milestoneIds)]
                : ['bail', 'nullable', 'string', ...$fieldRules];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(string $list): array
    {
        $messages = [...MilestoneDateFields::messages(), ...MilestoneDateFields::leadTimeMessages()];
        $messages['milestones.*.milestone_id.distinct'] = __('Each milestone can be saved only once.');
        $messages['milestones.*.milestone_id.in'] = __('This milestone is not part of the project.');

        return array_combine(
            array_map(fn (string $key) => $list.substr($key, strlen('milestones')), array_keys($messages)),
            $messages,
        );
    }

    /**
     * @param  array<mixed>  $rows  checked
     * @return list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>
     */
    public static function changes(array $rows): array
    {
        return array_values(array_map(function (array $row): array {
            $row['milestone_id'] = (int) $row['milestone_id'];

            if (isset($row['lead_days'])) {
                $row['lead_days'] = (int) $row['lead_days'];
            }

            return $row;
        }, $rows));
    }

    /**
     * @param  list<int>  $milestoneIds
     */
    private static function isNotOfTheFirst(array $milestoneIds): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail, Validator $validator) use ($milestoneIds): void {
            $id = data_get($validator->getData(), substr($attribute, 0, -strlen('lead_days')).'milestone_id');

            if ($value !== null && is_scalar($id) && (int) $id === ($milestoneIds[0] ?? null)) {
                $fail(__('The first milestone has no lead time: it counts from the milestone before.'));
            }
        };
    }
}
