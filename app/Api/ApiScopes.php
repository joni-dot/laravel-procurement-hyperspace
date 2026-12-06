<?php

namespace App\Api;

use InvalidArgumentException;

/**
 * Every API scope, registered by the modules while they boot, in the order they load. A scope nobody
 * registers can't be given to a client or a token, and a client that still has one stored reads nothing
 * with it. Filled once at boot and never changed by a request, so one instance serves the whole app.
 */
final class ApiScopes
{
    /** @var array<string, ApiScope> by value */
    private array $scopes = [];

    public function register(ApiScope $scope): void
    {
        if (isset($this->scopes[$scope->value])) {
            throw new InvalidArgumentException("API scope [{$scope->value}] is already registered.");
        }

        $this->scopes[$scope->value] = $scope;
    }

    /**
     * @return list<ApiScope>
     */
    public function all(): array
    {
        return array_values($this->scopes);
    }

    public function find(string $value): ?ApiScope
    {
        return $this->scopes[$value] ?? null;
    }

    /**
     * @return list<string>
     */
    public function values(): array
    {
        return array_keys($this->scopes);
    }

    /**
     * The records of each scope an admin limits to picked records.
     *
     * @return array<string, ApiScopeRecords> by scope value
     */
    public function records(): array
    {
        return array_filter(array_map(fn (ApiScope $scope) => $scope->records, $this->scopes));
    }

    /**
     * @return array<string, string> description by value, as Passport wants them
     */
    public function descriptions(): array
    {
        return array_map(fn (ApiScope $scope) => $scope->description(), $this->scopes);
    }
}
