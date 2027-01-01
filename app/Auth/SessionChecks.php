<?php

namespace App\Auth;

use Illuminate\Http\Request;

/**
 * Whether this request's session has passed the checks that sign out an account: a new password elsewhere
 * (EndSessionsWithOldPassword), new ways to sign in (EndOutdatedSessions) and a deactivated account
 * (EnsureUserIsActive, which runs last of them and marks the request).
 *
 * An answer drawn before then (a throttled request, say) must not show the account: its session may be one
 * these checks would have ended (ErrorAnswers).
 */
final class SessionChecks
{
    private const string PASSED = 'auth.session_checks_passed';

    public static function markPassed(Request $request): void
    {
        $request->attributes->set(self::PASSED, true);
    }

    public static function passed(Request $request): bool
    {
        return $request->attributes->get(self::PASSED) === true;
    }
}
