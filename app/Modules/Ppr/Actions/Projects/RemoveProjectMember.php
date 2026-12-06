<?php

namespace App\Modules\Ppr\Actions\Projects;

use App\Audit\AuditLog;
use App\Modules\Ppr\Models\ProjectMember;
use Illuminate\Support\Facades\DB;

class RemoveProjectMember
{
    public function __construct(
        private readonly EnsureProjectKeepsManager $ensureProjectKeepsManager,
        private readonly UnassignMemberFromPackages $unassignMemberFromPackages,
        private readonly AuditLog $auditLog,
    ) {}

    public function handle(ProjectMember $member): void
    {
        DB::transaction(function () use ($member) {
            $this->ensureProjectKeepsManager->handle($member);

            $this->unassignMemberFromPackages->handle($member, newRole: null);

            $this->auditLog->withoutRecording(fn () => $member->delete());
            $this->recordRemoval($member);
        });
    }

    /**
     * Records who left and with which role: a deleted row's entry would have no values, and the person's
     * name is shown from the entry once the member row is gone.
     */
    private function recordRemoval(ProjectMember $member): void
    {
        $definition = ProjectMember::auditDefinition();

        $this->auditLog->record(
            $definition,
            'deleted',
            $member->id,
            ['user_id' => [$member->user_id, null], 'role' => [$member->role, null]],
            $definition->contextOf($member),
        );
    }
}
