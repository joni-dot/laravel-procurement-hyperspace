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
 * (RefuseVisitorsWithTooManyFailedSignIns). Every attempt counts, and a successful one takes its count
 * back, so a whole office behind one address can still sign in. The `login` limiter counts per address
 * and visitor on top of this.
 */
final class FailedSignIns
{
    public const int PER_VISITOR_PER_MINUTE = 30;

    private const string COUNTED = 'failed-sign-ins.counted';

    private const string FORGIVEN = 'failed-sign-ins.forgiven';

    /**
     * Counts the attempt and refuses it if that takes the visitor over the limit. Counting and checking
     * are one step, so requests sent at the same moment can't all slip under the limit. Once per
     * request: Fortify may call the sign-in check twice for one attempt.
     */
    public static function countOrRefuse(Request $request): void
    {
        if ($request->attributes->get(self::COUNTED) === true) {
            return;
        }

        $request->attributes->set(self::COUNTED, true);
        $key = self::key($request);

        if (RateLimiter::hit($key, 60) <= self::PER_VISITOR_PER_MINUTE) {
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

    /** Takes back a successful attempt's count, once per request. */
    public static function forgive(Request $request): void
    {
        if ($request->attributes->get(self::COUNTED) !== true || $request->attributes->get(self::FORGIVEN) === true) {
            return;
        }

        $request->attributes->set(self::FORGIVEN, true);
        RateLimiter::decrement(self::key($request));
    }

    private static function key(Request $request): string
    {
        return 'sign-in-failures|'.VisitorAddress::forLimits($request);
    }
}
