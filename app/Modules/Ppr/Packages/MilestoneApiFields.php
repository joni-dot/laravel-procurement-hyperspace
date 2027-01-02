<?php

namespace App\Modules\Ppr\Packages;

use App\Rules\NotBoolean;
use Illuminate\Validation\Rule;

/**
 * The milestone dates and lead times another system may send, as a list with one row per milestone. Only the
 * fields a row has are changed.
 */
final class MilestoneApiFields
{
    public const int MAX_ROWS = 100;

    /**
     * @param  string  $list  where the list is in the request
     * @param  list<int>  $milestoneIds  the project's milestones
     * @return array<string, list<mixed>>
     */
    public static function rules(string $list, array $milestoneIds): array
    {
        $rules = [
            $list => ['sometimes', 'array', 'list', 'max:'.self::MAX_ROWS],
            "{$list}.*" => ['array:milestone_id,'.implode(',', array_keys(MilestoneDateFields::rules()))],
            // Checked against the ids read before, so the rows cost no query each.
            "{$list}.*.milestone_id" => ['bail', 'required', new NotBoolean, 'integer', 'distinct', Rule::in($milestoneIds)],
        ];

        foreach (MilestoneDateFields::rules() as $field => $fieldRules) {
            $rules["{$list}.*.{$field}"] = $field === 'lead_days'
                ? ['bail', new NotBoolean, ...$fieldRules]
                : ['bail', 'nullable', 'string', ...$fieldRules];
        }

        return $rules;
    }

    /**
     * The rows with no more than the rules need to refuse them, as Laravel's validator spells out everything in a
     * list it checks: of the unknown keys one, and of a list sent as a value one item.
     */
    public static function withoutJunk(mixed $rows): mixed
    {
        $known = array_flip(['milestone_id', ...array_keys(MilestoneDateFields::rules())]);

        return is_array($rows) ? array_map(fn (mixed $row) => is_array($row) ? [
            ...array_map(self::firstOfList(...), array_intersect_key($row, $known)),
            ...array_slice(array_fill_keys(array_keys(array_diff_key($row, $known)), null), 0, 1, preserve_keys: true),
        ] : $row, $rows) : $rows;
    }

    /**
     * An empty list stays one: "required" refuses it in other words.
     */
    public static function firstOfList(mixed $value): mixed
    {
        return is_array($value) && $value !== [] ? [0] : $value;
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
}
