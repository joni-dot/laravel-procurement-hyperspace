<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An id among those read before, for lists whose rows would otherwise cost a query each. Goes after "integer", with
 * "bail": compared as a number, so "+2" is 2 here as it is for "integer" and "exists".
 */
final readonly class KnownId implements ValidationRule
{
    /**
     * @param  list<int>  $ids
     */
    public function __construct(private array $ids, private string $message) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! in_array((int) $value, $this->ids, true)) {
            $fail($this->message);
        }
    }
}
