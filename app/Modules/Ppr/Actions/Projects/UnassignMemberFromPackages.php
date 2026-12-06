<?php

namespace App\Modules\Ppr\Actions\Projects;

use App\Audit\AuditLog;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\ProjectMember;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Takes a member off the packages their new role no longer allows them to own or buy,
 * or off all of them when they leave the project. Otherwise a package would keep naming
 * someone it can't have, and nobody could save it without first choosing someone else.
 */
class UnassignMemberFromPackages
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * @param  ProjectRole|null  $newRole  null when the member leaves the project
     */
    public function handle(ProjectMember $member, ?ProjectRole $newRole): void
    {
        if (! in_array($newRole, ProjectRole::owningPackages(), true)) {
            $this->unassign($member, 'owner_id');
        }

        if (! in_array($newRole, ProjectRole::buyingPackages(), true)) {
            $this->unassign($member, 'buyer_id');
        }
    }

    /**
     * One statement for every package, which returns the packages it changed for their histories: model events
     * don't fire for it.
     *
     * @param  'owner_id'|'buyer_id'  $column
     */
    private function unassign(ProjectMember $member, string $column): void
    {
        $packages = DB::select(
            "update packages set {$column} = null, updated_at = ? where company_id = ? and project_id = ? and {$column} = ? returning id, number, title",
            [now(), $member->company_id, $member->project_id, $member->user_id],
            useReadPdo: false,
        );

        $definition = Package::auditDefinition();
        $this->auditLog->recordMany(array_values(array_map(fn (stdClass $package): array => [
            'definition' => $definition,
            'event' => 'updated',
            'subject_id' => (int) $package->id,
            'changes' => [$column => [$member->user_id, null]],
            'context' => ['project_id' => $member->project_id, 'package_id' => (int) $package->id],
            'label' => "{$package->number} {$package->title}",
        ], $packages)));
    }
}
