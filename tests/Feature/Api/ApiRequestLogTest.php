<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\Api\AuthenticateApiClient;
use App\Http\Middleware\Api\GuardTokenEndpoint;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\RequireApiScope;
use App\Models\ApiClient;
use App\Modules\Srm\Models\Supplier;
use App\Providers\ApiServiceProvider;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The API's own log holds every call to one of its addresses, refused ones too, and a call is refused before any
 * record in its address is looked up (README "API for other systems").
 */
class ApiRequestLogTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
    }

    /** Laravel sorts middleware by its own list, so the order written in a routes file is not the order they run in. */
    public function test_every_api_route_checks_every_scope_before_looking_records_up()
    {
        // Building the kernel gives the router its middleware groups and the order to sort them in.
        $this->app->make(Kernel::class);
        $routes = array_filter(Router::getRoutes()->getRoutes(), fn (Route $route) => str_starts_with($route->uri(), 'api/v1/'));
        $this->assertGreaterThan(20, count($routes));
        $expected = [AuthenticateApiClient::class, ThrottleRequests::class, RequireApiScope::class, SubstituteBindings::class];

        foreach ($routes as $route) {
            $order = array_values(array_filter(
                array_map(fn (string $middleware) => Str::before($middleware, ':'), Router::gatherRouteMiddleware($route)),
                fn (string $middleware) => in_array($middleware, $expected, true),
            ));
            // Several limits or scopes in a row count as one step.
            $steps = array_values(array_filter($order, fn (string $middleware, int $index) => $middleware !== ($order[$index - 1] ?? null), ARRAY_FILTER_USE_BOTH));

            $this->assertSame($expected, $steps, (string) $route->getName());
        }
    }

    public function test_without_the_scope_a_record_that_exists_gets_the_same_answer_as_one_that_does_not()
    {
        $supplier = Supplier::factory()->create();
        $headers = $this->headersFor($this->createApiClient(['certificates:read']));

        foreach ([$supplier->id, $supplier->id + 1000, '99999999999999999999'] as $id) {
            $url = "/api/v1/suppliers/{$id}";

            $answers[] = [$this->getJson($url, $headers)->assertForbidden()->json(), $this->patchJson($url, [], $headers)->assertForbidden()->json()];
        }

        $this->assertSame([$answers[0]], array_values(array_unique($answers, SORT_REGULAR)));
    }

    public function test_calls_without_a_valid_token_are_logged_without_a_client_or_what_was_sent()
    {
        $log = $this->captureApiLog();

        $this->getJson('/api/v1/suppliers?status=active&updated_since=someone@example.com', ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
        $this->getJson('/api/v1/suppliers/1')->assertUnauthorized();
        $this->getJson('/api/v1/suppliers/'.str_repeat('9', 5000))->assertUnauthorized();

        $this->assertCount(3, $log->getRecords());
        $this->assertLogged($log, ['path' => 'api/v1/suppliers', 'status' => 401, 'client_id' => null, 'company_id' => null, 'query' => []]);
        $this->assertLogged($log, ['path' => 'api/v1/suppliers/1', 'status' => 401, 'client_id' => null, 'company_id' => null, 'query' => []]);
        $this->assertLessThan(250, max(array_map(fn (LogRecord $record) => strlen($record->context['path']), $log->getRecords())));
        $this->assertStringNotContainsString('not-a-token', (string) json_encode($log->getRecords()));
    }

    public function test_every_other_refused_call_is_logged_with_its_client()
    {
        $client = $this->createApiClient();
        $headers = $this->headersFor($client);
        $log = $this->captureApiLog();

        $this->getJson('/api/v1/certificates', $headers)->assertForbidden();
        $this->getJson('/api/v1/suppliers/999999', $headers)->assertNotFound();

        foreach (range(1, ApiServiceProvider::REQUESTS_PER_MINUTE - 2) as $ignored) {
            $this->getJson('/api/v1/suppliers/999999', $headers);
        }
        $this->getJson('/api/v1/suppliers', $headers)->assertTooManyRequests();

        $this->company->forceFill(['suspended_at' => now()])->save();
        $this->forgetRememberedClients();
        $this->getJson('/api/v1/categories', $headers)->assertForbidden();

        foreach (['certificates' => 403, 'suppliers/999999' => 404, 'suppliers' => 429, 'categories' => 403] as $path => $status) {
            $this->assertLogged($log, ['path' => "api/v1/{$path}", 'status' => $status, 'client_id' => $client->id, 'company_id' => $this->company->id]);
        }
    }

    /** No route answers these, so nothing of a route runs: not even the sign-in, so no client is named. */
    public function test_calls_that_reach_no_endpoint_are_logged_too()
    {
        $headers = $this->headersFor($this->createApiClient());
        $log = $this->captureApiLog();

        $this->deleteJson('/api/v1/suppliers', [], $headers)->assertMethodNotAllowed();
        $this->getJson('/api/v1/projects/9999999999999999999', $headers)->assertNotFound();
        $this->getJson('/api/v1/nothing', $headers)->assertNotFound();
        $this->getJson('/api/v1/someone@example.com', $headers)->assertNotFound();
        $this->postJson('/api/v1/suppliers', ['name' => "a\0b"], $headers)->assertBadRequest();

        $this->assertCount(5, $log->getRecords());
        foreach ([['DELETE', 'suppliers', 405], ['GET', 'projects/9999999999999999999', 404], ['GET', 'nothing', 404], ['POST', 'suppliers', 400]] as [$method, $path, $status]) {
            $this->assertLogged($log, ['method' => $method, 'path' => "api/v1/{$path}", 'status' => $status, 'client_id' => null]);
        }
        $this->assertLogged($log, ['path' => '(not logged)', 'status' => 404]);
    }

    public function test_only_the_api_is_logged_here()
    {
        $log = $this->captureApiLog();

        $this->get('/login')->assertOk();

        $this->assertCount(0, $log->getRecords());
    }

    /** The log is kept for 90 days, so nobody may fill the disk with calls that are refused anyway. */
    public function test_refused_calls_stop_filling_the_log_once_there_are_many()
    {
        $client = $this->createApiClient();
        $headers = $this->headersFor($client);
        $log = $this->captureApiLog();

        foreach (range(1, LogApiRequest::REFUSED_PER_MINUTE + 5) as $ignored) {
            $this->getJson('/api/v1/suppliers/1')->assertUnauthorized();
        }
        $this->assertCount(LogApiRequest::REFUSED_PER_MINUTE, $log->getRecords());

        // Another address has its own count, and so has a client over its limit; what it did before is all there.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->getJson('/api/v1/suppliers/1')->assertUnauthorized();
        $this->assertCount(LogApiRequest::REFUSED_PER_MINUTE + 1, $log->getRecords());
        $log->clear();

        foreach (range(1, ApiServiceProvider::REQUESTS_PER_MINUTE + LogApiRequest::REFUSED_PER_MINUTE + 5) as $ignored) {
            $this->getJson('/api/v1/suppliers/999999', $headers);
        }
        $this->assertCount(ApiServiceProvider::REQUESTS_PER_MINUTE + LogApiRequest::REFUSED_PER_MINUTE, $log->getRecords());
    }

    /** Refused before the request limit counts it, for as long as its token lasts. */
    public function test_a_suspended_companys_client_stops_filling_the_log_too()
    {
        $headers = $this->headersFor($this->createApiClient());
        $this->company->forceFill(['suspended_at' => now()])->save();
        $this->forgetRememberedClients();
        $log = $this->captureApiLog();

        foreach (range(1, LogApiRequest::REFUSED_PER_MINUTE + 5) as $ignored) {
            $this->getJson('/api/v1/suppliers', $headers)->assertForbidden();
        }

        $this->assertCount(LogApiRequest::REFUSED_PER_MINUTE, $log->getRecords());
    }

    /** A refused value is whatever was typed; one that was accepted is an id, a number, a date or a fixed choice. */
    public function test_the_filters_of_a_refused_call_are_logged_by_name_only()
    {
        $headers = $this->headersFor($this->createApiClient());
        $log = $this->captureApiLog();

        $this->getJson('/api/v1/suppliers?status=someone@example.com', $headers)->assertUnprocessable();
        $this->getJson('/api/v1/certificates?status=someone@example.com', $headers)->assertForbidden();
        $this->getJson('/api/v1/suppliers?status=active', $headers)->assertOk();

        $this->assertSame([['status' => '(not logged)'], ['status' => '(not logged)'], ['status' => 'active']], array_map(fn (LogRecord $record) => $record->context['query'], $log->getRecords()));
    }

    /** Refused before the token endpoint sees them, which logs every other request for a token itself. */
    public function test_token_requests_over_their_limit_are_logged_once_each_and_never_the_secret()
    {
        $client = $this->createApiClient();
        $log = $this->captureApiLog();

        foreach (range(1, 30) as $ignored) {
            $this->requestToken($client->id, $client->plainSecret)->assertOk();
        }
        $this->assertCount(30, $log->getRecords());
        $log->clear();

        foreach (range(1, LogApiRequest::REFUSED_PER_MINUTE + 5) as $ignored) {
            $this->requestToken($client->id, $client->plainSecret)->assertTooManyRequests();
        }
        $this->assertCount(LogApiRequest::REFUSED_PER_MINUTE, $log->getRecords());
        $this->assertLogged($log, ['client_id' => $client->id, 'grant_type' => 'client_credentials', 'status' => 429, 'ip' => '127.0.0.1']);
        $this->assertStringNotContainsString((string) $client->plainSecret, json_encode($log->getRecords(), JSON_THROW_ON_ERROR));

        // They are no failed tries, so the client gets its next token as soon as the minute is over.
        $this->travel(61)->seconds();
        $this->requestToken($client->id, $client->plainSecret)->assertOk();
    }

    public function test_a_blocked_token_request_is_logged_once()
    {
        $client = $this->createApiClient();
        foreach (range(1, GuardTokenEndpoint::MAX_FAILURES) as $ignored) {
            $this->requestToken($client->id, 'wrong-secret')->assertUnauthorized();
        }
        $log = $this->captureApiLog();

        $this->requestToken($client->id, $client->plainSecret)->assertTooManyRequests();

        $this->assertCount(1, $log->getRecords());
    }

    private function captureApiLog(): TestHandler
    {
        $log = new TestHandler;
        config(['logging.channels.api' => ['driver' => 'custom', 'via' => fn (): Logger => new Logger('testing', [$log])]]);
        Log::forgetChannel('api');

        return $log;
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertLogged(TestHandler $log, array $expected): void
    {
        foreach ($log->getRecords() as $record) {
            if (array_intersect_key($record->context, $expected) === array_intersect_key([...$record->context, ...$expected], $expected)) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail('Not logged: '.json_encode($expected));
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(ApiClient $client): array
    {
        return ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
    }
}
