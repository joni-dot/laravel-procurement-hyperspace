<?php

namespace App\Http\Middleware\Api;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Http\VisitorAddress;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a record of who read or changed what through the API, including refused requests. It is global middleware, as
 * a request can be refused before a route and its middleware run: an unknown address, a wrong method, invalid text.
 */
class LogApiRequest
{
    /**
     * Of the calls no request limit holds back: without a client, per address, and over its limit or from a suspended
     * company, per client. The log is kept for 90 days, so without this anyone could fill the disk with refused calls.
     */
    public const int REFUSED_PER_MINUTE = 60;

    /**
     * A client might put a credential in the address by mistake; it must not end up in the log.
     */
    private const array HIDDEN_QUERY_KEYS = ['access_token', 'client_secret', 'token'];

    /**
     * Real addresses are far shorter; one made of thousands of digits must not fill the log.
     */
    private const int MAX_PATH_LENGTH = 200;

    private const string NOT_LOGGED = '(not logged)';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1', 'api/v1/*')) {
            return $next($request);
        }

        $startedAt = hrtime(true);
        $response = $next($request);
        $durationMs = intdiv(hrtime(true) - $startedAt, 1_000_000);
        $client = $request->attributes->get(ApiClient::class);

        // Set once the client and its company are let in, just before the request limit counts the call.
        $isLetIn = $request->attributes->has(AccessToken::class);

        if ($isLetIn && $response->getStatusCode() !== Response::HTTP_TOO_MANY_REQUESTS) {
            $this->log($request, $response, $client, $durationMs);
        } else {
            self::whileRefusedCallsAreFew($request, $client, fn () => $this->log($request, $response, $client, $durationMs));
        }

        return $response;
    }

    public static function whileRefusedCallsAreFew(Request $request, ?ApiClient $client, Closure $log): void
    {
        $counter = $client === null ? 'address:'.VisitorAddress::forLimits($request) : 'client:'.$client->id;
        RateLimiter::attempt("api-log:{$counter}", self::REFUSED_PER_MINUTE, $log);
    }

    private function log(Request $request, Response $response, ?ApiClient $client, int $durationMs): void
    {
        Log::channel('api')->info('API request', [
            'client_id' => $client?->id,
            'company_id' => $client?->company_id,
            'method' => $request->method(),
            'path' => $this->path($request),
            // Anyone can call without a token and put anything there, so then not even the names are kept.
            'query' => $client === null ? [] : $this->query($request, $response),
            'status' => $response->getStatusCode(),
            'ip' => $request->ip(),
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * An address no route answers can hold anything, so it is kept only when it looks like one of the API's own.
     */
    private function path(Request $request): string
    {
        $isLikeOurs = $request->route() !== null || preg_match('~^api/v1[a-z0-9/-]*$~D', $request->path()) === 1;

        return $isLikeOurs ? Str::limit($request->path(), self::MAX_PATH_LENGTH) : self::NOT_LOGGED;
    }

    /**
     * A list's filters are worth keeping, but never what someone typed: free-text filters, and keys that are no filter
     * at all, are kept by name only, and so is every filter of a refused request, as its value may be why. A write's
     * address should hold nothing (its fields go in the body, which is never logged), so of whatever was put there only
     * the names are kept too.
     *
     * @return array<array-key, mixed>
     */
    private function query(Request $request, Response $response): array
    {
        $query = Arr::except($request->query(), self::HIDDEN_QUERY_KEYS);

        if (! $request->isMethodSafe()) {
            return array_keys($query);
        }

        $filtersToLog = $response->isSuccessful() ? $this->filtersToLog($request) : [];

        return Arr::map($query, fn (mixed $value, string|int $key) => in_array($key, $filtersToLog, true) ? $value : self::NOT_LOGGED);
    }

    /**
     * @return list<string>
     */
    private function filtersToLog(Request $request): array
    {
        $parameter = Arr::first($request->route()?->signatureParameters(['subClass' => CursorPagedRequest::class]) ?? []);
        $listRequest = $parameter === null ? null : Reflector::getParameterClassName($parameter);

        return $listRequest !== null && is_subclass_of($listRequest, CursorPagedRequest::class) ? (new $listRequest)->filtersToLog() : [];
    }
}
