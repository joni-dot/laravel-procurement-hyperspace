<?php

namespace App\Auth;

use App\Http\VisitorAddress;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

/**
 * Failed sign-ins per visitor address, whatever addresses they try. Each failed password check holds a
 * server worker for auth.timebox_duration, so a visitor over the limit is refused before any check
 * (RefuseVisitorsWithTooManyFailedSignIns). Successful sign-ins don't count, so a whole office behind
 * one address can still sign in. The `login` limiter counts per address and visitor on top of this.
 */
final class FailedSignIns
{
    public const int PER_VISITOR_PER_MINUTE = 30;

    public static function refuseIfTooMany(Request $request): void
    {
        $key = self::key($request);

        if (! RateLimiter::tooManyAttempts($key, self::PER_VISITOR_PER_MINUTE)) {
            return;
        }

        event(new Lockout($request));

        throw ValidationException::withMessages([
            Fortify::username() => __('auth.throttle', [
                'seconds' => $seconds = RateLimiter::availableIn($key),
                'minutes' => (int) ceil($seconds / 60),
            ]),
        ]);
    }

    /** Counted before the check, so requests sent at the same time can't all slip under the limit. */
    public static function count(Request $request): void
    {
        RateLimiter::hit(self::key($request), 60);
    }

    public static function forgive(Request $request): void
    {
        RateLimiter::decrement(self::key($request));
    }

    private static function key(Request $request): string
    {
        return 'sign-in-failures|'.VisitorAddress::forLimits($request);
    }
}
