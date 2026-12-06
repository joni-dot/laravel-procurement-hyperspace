<?php

namespace App\Audit;

use App\Models\ApiClient;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Core's own records in the audit log: the company itself, its members and its API clients. Only admins manage
 * them, so only admins see these entries.
 */
final class CoreAuditKind implements AuditKind
{
    public function definitions(): array
    {
        return [
            Company::auditDefinition(),
            Membership::auditDefinition(),
            ApiClient::auditDefinition(),
        ];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->whereRaw('false');
        }
    }

    public function urls(Collection $entries): array
    {
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => $this->urlOf($entry)])->all();
    }

    /**
     * The Administration page where the record is managed. The company itself has no page in the company.
     */
    private function urlOf(AuditEntry $entry): ?string
    {
        $route = match ($entry->subject_type) {
            'core.membership' => 'admin.users.index',
            'core.api_client' => 'admin.api-clients.index',
            default => null,
        };

        return $route === null ? null : route($route, absolute: false);
    }
}
