<?php

namespace App\Models;

use App\Api\ApiScopes;
use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laravel\Passport\Client;

/**
 * A system that reads company data through the API with the OAuth client credentials grant.
 *
 * A client belongs to one company and only ever sees that company's data. There is no company
 * scope on every query, because the token endpoint must find a client before any company is known;
 * the admin pages ask for the open company's clients explicitly instead.
 *
 * @property string $id
 * @property int $company_id
 * @property string $name
 * @property list<string> $scopes
 * @property int|null $responsible_user_id
 * @property bool $revoked
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable $created_at
 */
class ApiClient extends Client implements HasAuditDefinition
{
    use Audited;

    public const string GRANT_TYPE = 'client_credentials';

    /**
     * Saving the time on every call would add a write to each request, so it is refreshed at most this often.
     */
    private const int LAST_USED_PRECISION_MINUTES = 5;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * The audit log records a client's name, scopes and responsible person, and when it is revoked or gets a
     * new secret (events of their own, recorded by RevokeApiClient and RegenerateApiClientSecret). The secret
     * and its hash are never recorded. A client's id is a UUID, which an entry can't hold, so its entries are
     * known by the name kept with them. The records a scope is limited to (ApiScopeRecords) are a list each.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        $definition = AuditDefinition::forModel(self::class, 'core.api_client', __('API client'))
            ->text('name', __('Name'))
            ->list('scopes', __('Scopes'));

        foreach (app(ApiScopes::class)->records() as $records) {
            $definition->list($records->key(), $records->label());
        }

        return $definition
            ->member('responsible_user_id', __('Responsible person'))
            ->event('revoked', __('Revoked'))
            ->event('secret_regenerated', __('Secret regenerated'))
            // The secret is a secret; revoked is an event of its own; the rest is Passport's bookkeeping, the
            // same for every client (owner, provider, redirect URIs, grant types), or how recently it was used.
            ->ignore(['secret', 'revoked', 'owner_type', 'owner_id', 'provider', 'redirect_uris', 'grant_types', 'last_used_at'])
            ->label(fn (self $client) => $client->name);
    }

    /**
     * The scopes' names as the audit log keeps them.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function scopeNames(array $scopes): array
    {
        $registered = app(ApiScopes::class);

        return array_map(fn (string $scope) => $registered->find($scope)?->label() ?? $scope, $scopes);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofCompany(Builder $query, Company $company): void
    {
        $query->where('company_id', $company->id);
    }

    /**
     * A client in the address is looked up only among the open company's clients, so another
     * company's client is "not found", the same as one that doesn't exist.
     *
     * @param  Model|Relation<*, *, *>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBindingQuery($query, $value, $field = null): BuilderContract
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)
            ->where($this->qualifyColumn('company_id'), app(CurrentCompany::class)->id() ?? 0);
    }

    public function belongsToCurrentCompany(): bool
    {
        return $this->company_id === app(CurrentCompany::class)->id();
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('revoked', false);
    }

    public function revokeTokens(): void
    {
        $this->tokens()->where('revoked', false)->update(['revoked' => true]);
    }

    public function recordUse(): void
    {
        if ($this->last_used_at?->gt(now()->subMinutes(self::LAST_USED_PRECISION_MINUTES))) {
            return;
        }

        $this->forceFill(['last_used_at' => now()])->saveQuietly();
    }
}
