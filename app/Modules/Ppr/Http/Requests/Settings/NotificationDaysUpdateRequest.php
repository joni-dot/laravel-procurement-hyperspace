<?php

namespace App\Modules\Ppr\Http\Requests\Settings;

use App\Concerns\AcceptsWholeNumbers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class NotificationDaysUpdateRequest extends FormRequest
{
    use AcceptsWholeNumbers;

    /**
     * The database refuses anything above this too.
     */
    public const int MAX_DAYS = 90;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'notification_days' => ['required', 'integer', 'min:0', 'max:'.self::MAX_DAYS],
        ];
    }

    /**
     * The field's label is a whole question ("Remind me this many days before a date"), so the message says
     * what to type instead of repeating it.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = __('Type a whole number of days from 0 to :max.', ['max' => self::MAX_DAYS]);

        return array_fill_keys(['notification_days.required', 'notification_days.integer', 'notification_days.min', 'notification_days.max'], $message);
    }

    protected function prepareForValidation(): void
    {
        $this->acceptWholeNumbers('notification_days');
    }
}
