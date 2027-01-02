<?php

namespace App\Concerns;

/**
 * The rules of a day typed or sent as YYYY-MM-DD, for form requests (through DateValidationRules) and for classes
 * that share a record's field rules between a form and the API.
 */
trait DateRules
{
    /**
     * Days before 1900 are refused: none is real here, and the database has no year 0, which the format alone
     * would allow.
     *
     * @return list<string>
     */
    protected static function dateRules(): array
    {
        return ['date_format:Y-m-d', 'after_or_equal:1900-01-01'];
    }
}
