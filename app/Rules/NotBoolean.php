<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For whole numbers and ids in a JSON body: Laravel's "integer" rule reads true as 1, so a mistake in the system that
 * sends it would be saved as a real value. Goes before "integer", with "bail".
 */
class NotBoolean implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_bool($value)) {
            $fail(__('Send a number, not true or false.'));
        }
    }
}
