<?php

namespace App\Modules\Srm\Concerns;

/**
 * Contracts and certificates have up to a few email reminders, each a number of days before a date, typed in
 * a row of boxes. A message says which box is wrong ("Reminder 2 ..."), as the boxes are read out.
 */
trait ReminderDayMessages
{
    /**
     * @return array<string, string>
     */
    protected function reminderDayAttributes(): array
    {
        return [
            'reminder_days' => __('reminders'),
            'reminder_days.*' => __('reminder :position'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function reminderDayMessages(int $maxReminders): array
    {
        $wholeNumber = __('Reminder :position must be a whole number of days from 1 to 365.');

        return [
            'reminder_days.max' => __('Add at most :max reminders.', ['max' => $maxReminders]),
            'reminder_days.*.integer' => $wholeNumber,
            'reminder_days.*.between' => $wholeNumber,
            'reminder_days.*.distinct' => __('Reminder :position has the same number of days as another reminder.'),
        ];
    }
}
