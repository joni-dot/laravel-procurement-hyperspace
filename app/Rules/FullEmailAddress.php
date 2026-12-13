<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address whose domain has a dot and a real-looking ending, such as name@company.com. The email rule accepts
 * "anna@acme" and "anna@acme.c", which can't receive mail on the internet: almost always a typo, and an
 * invitation sent there is lost. Put it after the
 * email rule, with bail, so a value that isn't an address at all gets only that rule's message.
 */
class FullEmailAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $domain = is_string($value) ? substr((string) strrchr($value, '@'), 1) : '';

        // The last part names a top-level domain: letters (or punycode, "xn--…"), never digits only or one letter.
        if (preg_match('/^[^.]+(\.[^.]+)*\.[a-z][a-z0-9-]*[a-z0-9]$/iD', $domain) !== 1) {
            $fail(__('Enter a full email address, such as name@company.com.'));
        }
    }
}
