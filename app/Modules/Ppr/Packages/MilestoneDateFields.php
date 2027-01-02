<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Scheduling\Days;

/**
 * The limits of a package's milestone dates and lead times, the same for the Edit dates form and the API.
 */
final class MilestoneDateFields
{
    public const int MAX_LEAD_DAYS = 3650;

    /**
     * @return array<string, list<string>> by field
     */
    public static function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

        return [
            'planned_date' => $date,
            'forecast_date' => $date,
            'actual_date' => [...$date, 'before_or_equal:'.Days::latestToday()],
            'lead_days' => ['nullable', 'integer', 'between:0,'.self::MAX_LEAD_DAYS],
        ];
    }

    /**
     * @return array<string, string> for rows sent as "milestones"
     */
    public static function messages(): array
    {
        $dateRange = __('Enter a date between the years 2000 and 2100.');

        return [
            // Before the general date messages, because the first matching message is used.
            'milestones.*.actual_date.before_or_equal' => __('An actual date can’t be in the future.'),
            'milestones.*.*.date_format' => $dateRange,
            'milestones.*.*.after_or_equal' => $dateRange,
            'milestones.*.*.before_or_equal' => $dateRange,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function leadTimeMessages(): array
    {
        return [
            'milestones.*.lead_days.integer' => __('Enter the lead time as whole days.'),
            'milestones.*.lead_days.between' => __('Enter a lead time between 0 and :max days.', ['max' => number_format(self::MAX_LEAD_DAYS)]),
        ];
    }
}
