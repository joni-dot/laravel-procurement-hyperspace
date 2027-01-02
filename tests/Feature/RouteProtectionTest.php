<?php

namespace Tests\Feature;

use App\Api\ApiScopes;
use App\Auth\StrongSignIn;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Notification;
use App\Models\User;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\ProjectMember;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\FillsRouteRecords;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Goes through the app's real route list, so a new route is checked without a test of its own: guests
 * reach only the public routes, a viewer changes nothing and opens only what viewers may, and an id that
 * can't exist is "not found", never an error. An error answer names nothing of how the code is built.
 */
class RouteProtectionTest extends TestCase
{
    use FillsRouteRecords;
    use IssuesApiTokens;
    use RefreshDatabase;

    /** Routes anyone may call without signing in. */
    private const array PUBLIC_ROUTES = [
        '.well-known/passkey-endpoints',
        'api/oauth/token',
        'forgot-password',
        'health',
        'invitation',
        'invitation/{token}',
        'login',
        'passkeys/login',
        'passkeys/login/options',
        'reset-password',
        'reset-password/{token}',
        'two-factor-challenge',
        'up',
    ];

    /** Company pages a viewer with the viewer role in a project may open. */
    private const array VIEWER_MAY_OPEN = [
        'company.home',
        'dashboard',
        'notifications.index',
        'notifications.show',
        'projects.dashboard',
        'projects.index',
        'projects.members.index',
        'projects.packages.history',
        'projects.packages.index',
        'projects.packages.show',
        'projects.show',
        'suppliers.certificates.download',
        'suppliers.documents.download',
        'suppliers.history',
        'suppliers.index',
        'suppliers.show',
    ];

    /** The only changes a viewer may make in a company: to their own notifications. */
    private const array VIEWER_MAY_CHANGE = [
        'notifications.read-all',
        'notifications.update',
    ];

    /** Values that can't be the id of any record. */
    private const array IMPOSSIBLE_IDS = ['abc', '99999999999999999999999'];

    /** Signs that an answer tells how the code is built. */
    private const array CODE_DETAILS = ['SQLSTATE', 'App\\', 'Illuminate\\', 'vendor/', 'Stack trace', 'No query results', '.php'];

    /** Parameters that are not records of a company. */
    private const array OTHER_PARAMETERS = ['token' => 'not-a-token', 'id' => '1', 'passkey' => '1', 'tableKey' => 'srm.suppliers', 'invitation' => '1', 'year' => '2025'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->setUpPassportKeys();
    }

    public function test_guests_reach_only_the_public_routes()
    {
        $records = [...$this->recordsOfEveryKind($this->company), 'notification' => (string) Str::uuid()];
        $before = $this->databaseState();

        foreach ($this->routes() as $route) {
            foreach ($this->methods($route) as $method) {
                $response = $this->call($method, $this->url($route, $records));

                $this->assertNoCodeDetails($response, $method, $route);
                if (! in_array($route->uri(), self::PUBLIC_ROUTES, true)) {
                    $this->assertTrue(
                        $this->isRefused($response) || $response->isRedirect(route('login')),
                        "{$method} {$route->uri()} answered a guest with {$response->getStatusCode()}. Protect it, or add it to PUBLIC_ROUTES if anyone may call it.",
                    );
                }
            }
        }

        $this->assertSame($before, $this->databaseState(), 'A guest changed something.');
    }

    public function test_a_viewer_changes_nothing_and_opens_only_what_viewers_may()
    {
        $viewer = User::factory()->create();
        $records = $this->recordsOfEveryKind($this->company);
        ProjectMember::factory()->create(['project_id' => $records['project'], 'user_id' => $viewer->id, 'role' => ProjectRole::Viewer]);
        $records['notification'] = $this->notificationFor($viewer, (int) $records['project']);
        $this->notificationFor(User::factory()->admin()->create(), (int) $records['project']);
        $this->actingAs($viewer)->withSession(['auth.password_confirmed_at' => time()]);
        // Opening a company records it as the person's last one; done here, so it isn't counted as a change.
        $this->get(route('dashboard', ['company' => $this->company->slug]))->assertOk();
        // The viewer may mark their own notifications read; everyone else's must stay as they are.
        $before = [...$this->databaseState(except: ['notifications']), 'others notifications' => $this->notificationsOfOthers($viewer)];
        $opened = [];

        foreach ($this->companyRoutes() as $route) {
            foreach ($this->methods($route) as $method) {
                $response = $this->call($method, $this->companyRouteUrl($route, $this->company, $records));

                if (! $this->isRefused($response)) {
                    $opened[] = $method === 'GET' ? (string) $route->getName() : "{$method} {$route->getName()}";
                }
            }
        }

        $this->assertEqualsCanonicalizing(
            [...self::VIEWER_MAY_OPEN, ...array_map(fn (string $name) => $this->methodOf($name).' '.$name, self::VIEWER_MAY_CHANGE)],
            $opened,
            'A viewer reached a route that should refuse them, or no longer reaches one they may.',
        );
        $this->assertSame(
            $before,
            [...$this->databaseState(except: ['notifications']), 'others notifications' => $this->notificationsOfOthers($viewer)],
            'A viewer changed something.',
        );
    }

    public function test_an_id_that_cannot_exist_is_not_found_without_an_error()
    {
        config(['app.debug' => false]);
        $admin = User::factory()->admin()->create();
        $platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->create();
        $records = $this->recordsOfEveryKind($this->company);
        $records['notification'] = $this->notificationFor($admin, (int) $records['project']);

        foreach ($this->routes()->reject(fn (Route $route) => str_starts_with($route->uri(), 'api/')) as $route) {
            $user = str_starts_with($route->uri(), 'platform/') ? $platformAdmin : $admin;

            // Inside a company the company comes first and is a slug; the platform pages take it by id.
            $parameters = str_starts_with($route->uri(), '{company}') ? array_diff($route->parameterNames(), ['company']) : $route->parameterNames();

            foreach ($parameters as $parameter) {
                foreach (self::IMPOSSIBLE_IDS as $id) {
                    foreach ($this->methods($route) as $method) {
                        $url = $this->url($route, [...$records, $this->routeRecordKey($route, $parameter) => $id]);
                        $response = $this->actingAs($user)
                            ->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $user->id])
                            ->call($method, $url);

                        $this->assertLessThan(500, $response->getStatusCode(), "{$method} {$url} failed: ".$response->exception?->getMessage());
                        $this->assertNoCodeDetails($response, $method, $route);
                    }
                }
            }
        }
    }

    /**
     * The API's own records are found for a client that may read them all, so only the impossible id is wrong.
     */
    public function test_an_api_id_that_cannot_exist_is_not_found_without_an_error()
    {
        config(['app.debug' => false]);
        $records = $this->recordsOfEveryKind($this->company);
        $client = $this->createApiClient(app(ApiScopes::class)->values());
        app(ProjectApiAccess::class)->replace($client, [(int) $records['project']]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        $apiRoutes = $this->routes()->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/') && $route->parameterNames() !== []);

        foreach ($apiRoutes as $route) {
            foreach ($this->methods($route) as $method) {
                // An empty change is a valid one, so a PATCH answers like a read. POST and PUT need their fields: an
                // empty one is refused for those, which shows the record itself was found.
                $this->json($method, $this->url($route, $records), [], $headers)
                    ->assertStatus(in_array($method, ['POST', 'PUT'], true) ? 422 : 200);

                foreach ($route->parameterNames() as $parameter) {
                    foreach (self::IMPOSSIBLE_IDS as $id) {
                        $response = $this->json($method, $this->url($route, [...$records, $parameter => $id]), [], $headers);

                        $response->assertNotFound();
                        $this->assertNoCodeDetails($response, $method, $route);
                    }
                }
            }
        }
    }

    /** Unnamed limits share one counter per person or address, also those a package adds to its own routes. */
    public function test_every_rate_limit_has_a_name()
    {
        $unnamed = $this->routes()
            ->flatMap(fn (Route $route) => collect($route->gatherMiddleware())
                ->filter(fn (mixed $middleware) => is_string($middleware) && preg_match('/^throttle(:\d+(,\d+)?)?$/D', $middleware) === 1)
                ->map(fn (string $middleware) => "{$route->uri()}: {$middleware}"));

        $this->assertSame([], $unnamed->values()->all());
    }

    public function test_a_crash_answers_without_its_details()
    {
        config(['app.debug' => false]);
        Router::middleware('web')->get('/settings/crash-for-test', fn () => throw new RuntimeException('Secret detail SQLSTATE /var/www/app.php'));

        foreach ([[], ['Accept' => 'application/json'], ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]] as $headers) {
            $response = $this->withHeaders($headers)->get('/settings/crash-for-test');

            $response->assertServerError();
            $this->assertStringNotContainsString('Secret detail', (string) $response->getContent());
            $this->assertNoCodeDetails($response, 'GET', null);
        }
    }

    /**
     * @return Collection<int, Route>
     */
    private function routes(): Collection
    {
        return collect(Router::getRoutes()->getRoutes())->values();
    }

    /**
     * @return Collection<int, Route>
     */
    private function companyRoutes(): Collection
    {
        return $this->routes()->filter(fn (Route $route) => str_starts_with($route->uri(), '{company}'))->values();
    }

    /**
     * @return list<string>
     */
    private function methods(Route $route): array
    {
        return array_values(array_diff($route->methods(), ['HEAD']));
    }

    private function methodOf(string $routeName): string
    {
        return $this->methods(Router::getRoutes()->getByName($routeName) ?? $this->fail("No route {$routeName}."))[0];
    }

    /**
     * Any route's address: inside the company for company routes, the company's id on the platform pages.
     *
     * @param  array<string, int|string>  $records
     */
    private function url(Route $route, array $records): string
    {
        if (str_starts_with($route->uri(), '{company}')) {
            return $this->companyRouteUrl($route, $this->company, $records);
        }

        $uri = $route->uri();
        foreach ($route->parameterNames() as $name) {
            $value = $records[$name] ?? ($name === 'company' ? $this->company->id : self::OTHER_PARAMETERS[$name] ?? $this->fail("Add a value for {{$name}} to OTHER_PARAMETERS."));
            $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], rawurlencode((string) $value), $uri);
        }

        return '/'.ltrim($uri, '/');
    }

    private function isRefused(TestResponse $response): bool
    {
        return in_array($response->getStatusCode(), [401, 403, 404, 405], true);
    }

    private function assertNoCodeDetails(TestResponse $response, string $method, ?Route $route): void
    {
        // Pages carry the app's own markup; only error answers and JSON are checked.
        if ($response->getStatusCode() < 400 && ! str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            return;
        }

        foreach (self::CODE_DETAILS as $detail) {
            $this->assertStringNotContainsString($detail, (string) $response->getContent(), "{$method} {$route?->uri()} tells how the code is built.");
        }
    }

    private function notificationFor(User $person, int $projectId): string
    {
        $notification = new Notification;
        $notification->forceFill([
            'id' => (string) Str::uuid(),
            'type' => 'package_assigned',
            'notifiable_type' => $person->getMorphClass(),
            'notifiable_id' => $person->id,
            'project_id' => $projectId,
            'data' => ['params' => []],
        ])->save();

        return $notification->id;
    }

    private function notificationsOfOthers(User $person): string
    {
        return (string) DB::scalar(
            "SELECT md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) FROM notifications t WHERE notifiable_id <> ?",
            [$person->id],
        );
    }

    /**
     * A fingerprint of every table, to prove that refused requests changed nothing.
     *
     * @param  list<string>  $except
     * @return array<string, string>
     */
    private function databaseState(array $except = []): array
    {
        return collect(DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"))
            ->pluck('table_name')
            ->reject(fn (string $table) => in_array($table, [...$except, 'migrations'], true))
            ->sort()
            ->mapWithKeys(fn (string $table) => [$table => (string) DB::scalar("SELECT md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) FROM \"{$table}\" t")])
            ->all();
    }
}
