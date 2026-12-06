<?php

namespace App\Policies;

use App\Models\User;

/**
 * The company's whole audit log is for its admins. Everyone else reads only the history pages of records
 * they may open (AuditEntry::visibleTo()).
 */
class AuditEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
