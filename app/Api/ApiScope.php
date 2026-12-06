<?php

namespace App\Api;

use Closure;

/**
 * Something an API client may read or change, such as "suppliers:read". Modules register their own in ApiScopes,
 * so Core never names a module's data. Label and description are closures so they are translated
 * in the language of the request that shows them, not the one that booted the app.
 */
final readonly class ApiScope
{
    /**
     * @param  Closure(): string  $label
     * @param  Closure(): string  $description
     * @param  ApiScopeRecords|null  $records  set when an admin picks which records the scope covers
     * @param  bool  $restricted  gives data that only some roles see in the app, so the admin is warned before ticking it
     * @param  list<string>  $requires  scopes a client must also have, such as reading what it may change
     */
    public function __construct(
        public string $value,
        private Closure $label,
        private Closure $description,
        public ?ApiScopeRecords $records = null,
        public bool $restricted = false,
        public array $requires = [],
    ) {}

    public function label(): string
    {
        return ($this->label)();
    }

    public function description(): string
    {
        return ($this->description)();
    }
}
