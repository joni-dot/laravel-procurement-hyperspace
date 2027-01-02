<?php

namespace Tests\Feature\Api;

use App\Api\ApiScope;
use App\Api\ApiScopes;
use App\Http\Middleware\Api\RequireApiScope;
use App\Models\ApiClient;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ApiScopesTest extends TestCase
{
    public function test_each_module_registers_its_own_scopes_in_the_order_the_modules_load()
    {
        $this->assertSame(['suppliers:read', 'suppliers:write', 'ratings:read', 'certificates:read', 'certificates:write', 'contracts:read', 'spend:read', 'spend:write', 'projects:read', 'projects:write'], app(ApiScopes::class)->values());
    }

    public function test_tokens_can_be_issued_for_exactly_the_registered_scopes()
    {
        $this->assertSame(app(ApiScopes::class)->values(), Passport::scopeIds());
        $this->assertSame(app(ApiScopes::class)->values(), Passport::defaultScopes());
    }

    public function test_only_the_projects_scope_is_limited_to_records_an_admin_picks()
    {
        $scopes = app(ApiScopes::class);

        $this->assertNull($scopes->find('suppliers:read')?->records);
        $this->assertSame('projects', $scopes->find('projects:read')?->records?->key());
        $this->assertSame(['projects:read'], array_keys($scopes->records()));
    }

    /**
     * Contract details and spend are for buyers and admins only in the app, so the admin is warned before giving them
     * to a system.
     */
    public function test_only_the_contracts_and_spend_scopes_give_restricted_data()
    {
        $restricted = array_values(array_filter(app(ApiScopes::class)->all(), fn (ApiScope $scope) => $scope->restricted));

        $this->assertSame(['contracts:read', 'spend:read', 'spend:write'], array_map(fn (ApiScope $scope) => $scope->value, $restricted));
    }

    /**
     * A client that changes records finds them by reading, and gets the changed record back.
     */
    public function test_every_write_scope_needs_its_read_scope_and_that_scope_is_registered()
    {
        $requiring = array_filter(app(ApiScopes::class)->all(), fn (ApiScope $scope) => $scope->requires !== []);

        $this->assertSame([
            'suppliers:write' => ['suppliers:read'],
            'certificates:write' => ['certificates:read'],
            'spend:write' => ['spend:read'],
            'projects:write' => ['projects:read'],
        ], array_combine(
            array_map(fn (ApiScope $scope) => $scope->value, $requiring),
            array_map(fn (ApiScope $scope) => $scope->requires, $requiring),
        ));

        foreach ($requiring as $scope) {
            foreach ($scope->requires as $required) {
                $this->assertNotNull(app(ApiScopes::class)->find($required));
            }
        }
    }

    /**
     * A data route without a scope check would be open to every client of the company, whatever an admin ticked. A
     * route that joins two modules' data checks both scopes.
     */
    public function test_every_data_route_of_the_api_checks_a_registered_scope()
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/v1/'));

        $this->assertNotEmpty($routes);

        foreach ($routes as $route) {
            $scopes = collect($route->gatherMiddleware())
                ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, RequireApiScope::class.':'))
                ->map(fn (string $middleware) => substr($middleware, strlen(RequireApiScope::class.':')));

            $this->assertNotEmpty($scopes, "{$route->uri()} must check a scope.");

            foreach ($scopes as $scope) {
                $this->assertNotNull(app(ApiScopes::class)->find($scope), "{$route->uri()} checks {$scope}, which nobody registered.");
            }
        }
    }

    public function test_an_unknown_scope_is_not_found()
    {
        $this->assertNull(app(ApiScopes::class)->find('orders:read'));
    }

    public function test_a_scope_cannot_be_registered_twice()
    {
        $this->expectException(InvalidArgumentException::class);

        app(ApiScopes::class)->register(new ApiScope('suppliers:read', fn () => 'Again', fn () => 'Again'));
    }

    public function test_the_audit_log_names_scopes_by_their_labels_and_keeps_an_unknown_one_as_it_is()
    {
        $this->assertSame(['Read suppliers', 'Read projects', 'gone:read'], ApiClient::scopeNames(['suppliers:read', 'projects:read', 'gone:read']));
    }

    public function test_the_api_client_audit_entry_has_a_list_for_each_scope_with_records()
    {
        $field = ApiClient::auditDefinition()->field('projects');

        $this->assertNotNull($field);
        $this->assertSame('list', $field->type->value);
    }
}
