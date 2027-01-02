<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\Api\AuthenticateApiClient;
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
    public function test_every_api_route_logs_first_and_checks_the_scope_before_looking_records_up()
    {
        // Building the kernel gives the router its middleware groups and the order to sort them in.
        $this->app->make(Kernel::class);
        $routes = array_filter(Router::getRoutes()->getRoutes(), fn (Route $route) => str_starts_with($route->uri(), 'api/v1/'));
        $this->assertGreaterThan(20, count($routes));

        foreach ($routes as $route) {
            $order = array_values(array_unique(array_filter(
                array_map(fn (string $middleware) => Str::before($middleware, ':'), Router::gatherRouteMiddleware($route)),
                fn (string $middleware) => in_array($middleware, [LogApiRequest::class, AuthenticateApiClient::class, ThrottleRequests::class, RequireApiScope::class, SubstituteBindings::class], true),
            )));

            $this->assertSame([LogApiRequest::class, AuthenticateApiClient::class, ThrottleRequests::class, RequireApiScope::class, SubstituteBindings::class], $order, (string) $route->getName());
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
