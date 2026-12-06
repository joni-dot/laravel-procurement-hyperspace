<?php

namespace App\Modules\Ppr\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Models\User;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Models\ProjectMember;
use App\Modules\Ppr\Models\ProjectMilestone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Changes to projects and everything in them. Every entry names its project (project_id), so people see the
 * entries of the projects they can see, the same rule as the project pages (Project::visibleTo()).
 */
final class ProjectAuditKind implements AuditKind
{
    public function definitions(): array
    {
        return [
            Project::auditDefinition(),
            ProjectMember::auditDefinition(),
            ProjectCategory::auditDefinition(),
            ProjectMilestone::auditDefinition(),
            Package::auditDefinition(),
            PackageMilestone::auditDefinition(),
        ];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        self::onlyInVisibleProjects($query, $user);
    }

    public function urls(Collection $entries): array
    {
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => $this->urlOf($entry)])->all();
    }

    private function urlOf(AuditEntry $entry): ?string
    {
        return self::pageOf($entry);
    }

    /**
     * Entries of the projects the person can see, by the entry's project column. Shared with the Sourcing module's
     * entries, which belong to a project's package too.
     *
     * @param  Builder<AuditEntry>  $query
     */
    public static function onlyInVisibleProjects(Builder $query, User $user): void
    {
        $visibleProjects = Project::query()->visibleTo($user);

        // Someone who sees every project (an admin) needs no condition, which keeps the company's log on its index.
        if ($visibleProjects->getQuery()->wheres !== []) {
            $query->whereIn('audit_entries.project_id', $visibleProjects->select('projects.id'));
        }
    }

    /**
     * The package's page for an entry about a package or something on it, else the project's page.
     */
    public static function pageOf(AuditEntry $entry): ?string
    {
        $projectId = $entry->getAttribute('project_id');
        $packageId = $entry->getAttribute('package_id');

        return match (true) {
            $projectId !== null && $packageId !== null => route('projects.packages.show', ['project' => $projectId, 'package' => $packageId], absolute: false),
            $projectId !== null => route('projects.show', ['project' => $projectId], absolute: false),
            default => null,
        };
    }
}
