<?php

namespace App\Http\Middleware;

use App\Auth\FailedSignIns;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Counts a sign-in attempt and refuses a visitor over the failed sign-in limit before Fortify checks
 * the password. Fortify runs that check inside a timebox, which waits auth.timebox_duration even when
 * the check refuses, so a visitor over the limit would otherwise hold a server worker that long on
 * every attempt. Someone already signed in is left to Fortify, which sends them on without a check.
 */
class RefuseVisitorsWithTooManyFailedSignIns
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs('login.store') && $request->user() === null) {
            FailedSignIns::countOrRefuse($request);
        }

        return $next($request);
    }
}
