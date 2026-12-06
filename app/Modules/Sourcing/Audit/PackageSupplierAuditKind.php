<?php

namespace App\Modules\Sourcing\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Models\User;
use App\Modules\Ppr\Audit\ProjectAuditKind;
use App\Modules\Sourcing\Models\PackageSupplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The suppliers on a project's packages. Each entry names its project, package and supplier, so it shows in the
 * package's and the project's history and on the supplier's history page, but only to people who can see the
 * project, the same rule as the package page (and the supplier page's list of packages).
 */
final class PackageSupplierAuditKind implements AuditKind
{
    public function definitions(): array
    {
        return [PackageSupplier::auditDefinition()];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        ProjectAuditKind::onlyInVisibleProjects($query, $user);
    }

    public function urls(Collection $entries): array
    {
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => $this->urlOf($entry)])->all();
    }

    private function urlOf(AuditEntry $entry): ?string
    {
        return ProjectAuditKind::pageOf($entry);
    }
}
