<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Counts failed sign-ins by the address as typed. Fortify would look up its account first, after the
 * padded time of a failed sign-in has ended, so a known address would take slightly longer than an
 * unknown one and tell who has an account.
 */
final class SignInAttemptCounter extends LoginRateLimiter
{
    protected function resolveUser(Request $request): null
    {
        return null;
    }
}
