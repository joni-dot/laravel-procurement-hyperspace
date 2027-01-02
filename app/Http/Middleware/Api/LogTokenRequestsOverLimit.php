<?php

namespace App\Http\Middleware\Api;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs the requests for a token that the limit per minute refuses before GuardTokenEndpoint sees them. That one can't
 * run before the limit: it would count them as failed tries and block a system that only asked too often.
 */
class LogTokenRequestsOverLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS && ! GuardTokenEndpoint::hasLogged($request)) {
            LogApiRequest::whileRefusedCallsAreFew($request, null, fn () => GuardTokenEndpoint::log('warning', 'Token request over the limit', $request, $response->getStatusCode()));
        }

        return $response;
    }
}
