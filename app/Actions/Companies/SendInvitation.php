<?php

namespace App\Actions\Companies;

use App\Audit\AuditLog;
use App\Models\Membership;
use App\Notifications\UserInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Emails a fresh invitation link. Only a hash of the token is stored, and a new link replaces the
 * old one, so only the latest email works.
 */
class SendInvitation
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(Membership $membership): void
    {
        $token = Str::random(64);

        DB::transaction(function () use ($membership, $token): void {
            $membership->forceFill([
                'invitation_token' => hash('sha256', $token),
                'invitation_sent_at' => now(),
            ])->save();

            // The token and the time are not recorded fields, so the save records nothing. Inviting someone
            // records its own entry instead of this one (InviteMember).
            $this->auditLog->inCompany($membership->company, fn () => $this->auditLog->record(
                Membership::auditDefinition(), 'invitation_sent', $membership->id,
            ));
        });
        $membership->plainInvitationToken = $token;

        $membership->user->notify(new UserInvitation(
            token: $token,
            companyName: $membership->company->name,
            hasAccount: $membership->user->password !== null,
            expiresInDays: intdiv(Membership::invitationLifetimeInMinutes(), 60 * 24),
        ));
    }
}
