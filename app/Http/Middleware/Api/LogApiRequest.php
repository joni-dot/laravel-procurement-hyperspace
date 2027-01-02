<?php

namespace App\Http\Middleware\Api;

use App\Http\Requests\Api\CursorPagedRequest;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Reflector;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a record of who read what through the API, including refused requests.
 */
class LogApiRequest
{
    /**
     * A client might put a credential in the address by mistake; it must not end up in the log.
     */
    private const array HIDDEN_QUERY_KEYS = ['access_token', 'client_secret', 'token'];

    private const string NOT_LOGGED = '(not logged)';

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);

        $response = $next($request);

        Log::channel('api')->info('API request', [
            'client_id' => $request->attributes->get(ApiClient::class)?->id,
            'company_id' => $request->attributes->get(ApiClient::class)?->company_id,
            'method' => $request->method(),
            'path' => $request->path(),
            'query' => $this->query($request),
            'status' => $response->getStatusCode(),
            'ip' => $request->ip(),
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
        ]);

        return $response;
    }

    /**
     * A list's filters are worth keeping, but never what someone typed: free-text filters, and keys that are no filter
     * at all, are kept by name only. A write's address should hold nothing (its fields go in the body, which is never
     * logged), so of whatever was put there only the names are kept too.
     *
     * @return array<array-key, mixed>
     */
    private function query(Request $request): array
    {
        $query = Arr::except($request->query(), self::HIDDEN_QUERY_KEYS);

        if (! $request->isMethodSafe()) {
            return array_keys($query);
        }

        $filtersToLog = $this->filtersToLog($request);

        return Arr::map($query, fn (mixed $value, string|int $key) => in_array($key, $filtersToLog, true) ? $value : self::NOT_LOGGED);
    }

    /**
     * Read from the route, not from the checked request, so a request that was refused or found nothing is logged by
     * the same rule.
     *
     * @return list<string>
     */
    private function filtersToLog(Request $request): array
    {
        $parameter = Arr::first($request->route()?->signatureParameters(['subClass' => CursorPagedRequest::class]) ?? []);
        $listRequest = $parameter === null ? null : Reflector::getParameterClassName($parameter);

        return $listRequest !== null && is_subclass_of($listRequest, CursorPagedRequest::class) ? (new $listRequest)->filtersToLog() : [];
    }
}
