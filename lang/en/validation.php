<?php

/*
 * Laravel's own validation messages that read better in plain words. Everything not listed here comes from
 * the framework's file. A new language needs its own copy (`sail artisan lang:publish`, README "Languages").
 */

return [
    'integer' => 'The :attribute field must be a whole number.',
    'max' => [
        'string' => 'The :attribute field must not be longer than :max characters.',
    ],
];
