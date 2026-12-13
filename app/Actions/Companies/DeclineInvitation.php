<?php

namespace App\Actions\Companies;

use App\Audit\AuditActor;
use App\Audit\AuditLog;
use App\Models\Membership;
use App\Monitoring\SecurityEvents;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Removes an invitation the person doesn't want. It never became a membership, so nothing in the
 * company refers to it and there is no history to keep.
 *
 * Demo companies are the exception: their made-up data names the first admin (the project manager, package
 * owner), and the database keeps every named person a member. A declined invitation there is withdrawn
 * instead, the same way the platform withdraws a first admin's mistyped invitation. That covers every
 * invitation of a demo company, which does no harm: inviting the person again brings the same row back.
 */
class DeclineInvitation
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(Membership $membership): void
    {
        if ($membership->joined_at !== null) {
            throw new LogicException('A membership the person has joined is deactivated, never deleted.');
        }

        DB::transaction(function () use ($membership): void {
            $this->auditLog->withoutRecording(fn () => $membership->company->is_demo
                ? $membership->forceFill(['deactivated_at' => now(), 'invitation_token' => null])->save()
                : $membership->delete());

            // Recorded as the invited person's doing, without their id: they never joined, so the log has no name of
            // theirs to show (naming them would show their account's own name, and so that the address has an account).
            $this->auditLog->inCompany($membership->company, fn () => $this->auditLog->actingAs(
                AuditActor::invitedPerson(),
                fn () => $this->auditLog->record(Membership::auditDefinition(), 'declined', $membership->id),
            ));
        });

        SecurityEvents::invitationDeclined($membership);
    }
}
