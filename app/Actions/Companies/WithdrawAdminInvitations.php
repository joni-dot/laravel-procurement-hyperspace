<?php

namespace App\Actions\Companies;

use App\Audit\AuditLog;
use App\Enums\Role;
use App\Models\Company;
use App\Models\Membership;

/**
 * Withdraws the company's admin invitations that are still waiting, so their links stop working: when the
 * platform invites a corrected first admin, or makes one of the members the admin. One update for them all,
 * which no model event sees, so each withdrawn invitation is recorded here.
 */
class WithdrawAdminInvitations
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(Company $company, ?Membership $except = null): void
    {
        $invitations = Membership::query()
            ->where('company_id', $company->id)
            ->when($except, fn ($query, Membership $membership) => $query->whereKeyNot($membership->id))
            ->where('role', Role::Admin)
            ->pendingInvitation();

        $ids = array_values(array_map(intval(...), (clone $invitations)->pluck('id')->all()));

        if ($ids === []) {
            return;
        }

        $now = now();
        $invitations->update(['deactivated_at' => $now, 'invitation_token' => null, 'updated_at' => $now]);

        $definition = Membership::auditDefinition();
        $this->auditLog->inCompany($company, fn () => $this->auditLog->recordMany(array_map(fn (int $id) => [
            'definition' => $definition,
            'event' => 'invitation_withdrawn',
            'subject_id' => $id,
            'changes' => ['deactivated_at' => [null, $now]],
        ], $ids)));
    }
}
