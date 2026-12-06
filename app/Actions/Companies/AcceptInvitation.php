<?php

namespace App\Actions\Companies;

use App\Audit\AuditActor;
use App\Audit\AuditLog;
use App\Models\Membership;

/**
 * Makes an invitation a membership the person can work in. The link stops working at once.
 */
class AcceptInvitation
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(Membership $membership): void
    {
        // The person joining is the one who did it, even when they are signed in only afterwards (a new account).
        $this->auditLog->actingAs(AuditActor::user($membership->user), fn () => $membership->forceFill([
            'joined_at' => now(),
            'invitation_token' => null,
        ])->save());

        $membership->user->forgetMemberships();
    }
}
