<?php

namespace App\Http\Middleware;

use App\Auth\FailedSignIns;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a visitor over the failed sign-in limit before Fortify checks the password. Fortify runs
 * that check inside a timebox, which waits auth.timebox_duration even when the check refuses, so a
 * visitor over the limit would otherwise hold a server worker that long on every attempt.
 */
class RefuseVisitorsWithTooManyFailedSignIns
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs('login.store')) {
            FailedSignIns::refuseIfTooMany($request);
        }

        return $next($request);
    }
}
