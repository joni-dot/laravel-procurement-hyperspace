<?php

namespace Tests\Feature\Api;

use App\Api\ApiScopes;
use App\Http\Middleware\Api\GuardTokenEndpoint;
use App\Http\Middleware\Api\RequireApiScope;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\PurchaseType;
use App\Modules\Ppr\Http\Requests\Api\V1\ChangePackagesRequest;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Risk\RiskLevel as PackageRiskLevel;
use App\Modules\Ppr\Risk\RiskReason;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Enums\CertificateStatus;
use App\Modules\Srm\Enums\ContractHealth;
use App\Modules\Srm\Enums\ContractStatus;
use App\Modules\Srm\Enums\Currency;
use App\Modules\Srm\Enums\DeliveryTerm;
use App\Modules\Srm\Enums\RiskLevel as SupplierRiskLevel;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use App\Modules\Srm\Models\SupplierSpend;
use App\Providers\ApiServiceProvider;
use BackedEnum;
use cebe\openapi\Reader;
use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Schema;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use League\OpenAPIValidation\Schema\SchemaValidator;
use Osteel\OpenApi\Testing\Exceptions\ValidationException;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The published description of the API (resources/api/openapi.yaml) must stay true: every route is in it,
 * real answers of every endpoint, successes and errors, match it field for field, and so do real requests
 * of the endpoints that take a body.
 */
class ApiDescriptionTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    public const string DESCRIPTION = 'resources/api/openapi.yaml';

    private const array HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** The enums the description lists the values of, by the name of their schema. */
    private const array ENUMS = [
        'SupplierStatus' => SupplierStatus::class,
        'SupplierRiskLevel' => SupplierRiskLevel::class,
        'Currency' => Currency::class,
        'DeliveryTerm' => DeliveryTerm::class,
        'PackageStatus' => PackageStatus::class,
        'PurchaseType' => PurchaseType::class,
        'PackageRiskLevel' => PackageRiskLevel::class,
        'RiskReason' => RiskReason::class,
        'ContractStatus' => ContractStatus::class,
        'ContractHealth' => ContractHealth::class,
        'CertificateStatus' => CertificateStatus::class,
        'QuoteStatus' => QuoteStatus::class,
    ];

    private static ?ValidatorInterface $validator = null;

    /** @var array<string, mixed>|null */
    private static ?array $parsed = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        // Answers are checked as a production server sends them: debug mode adds the exception and its trace.
        config(['app.debug' => false]);
    }

    public function test_every_api_route_is_described_and_every_described_operation_is_a_route()
    {
        $routes = collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/'))
            ->flatMap(fn (Route $route) => array_map(
                fn (string $method) => strtoupper($method).' /'.$route->uri(),
                array_diff($route->methods(), ['HEAD']),
            ))
            ->sort()->values()->all();

        $this->assertNotEmpty($routes);
        $this->assertSame($routes, $this->describedOperations());
    }

    public function test_the_described_scopes_are_the_registered_ones_and_each_operation_needs_its_routes_scope()
    {
        $flows = $this->description()['components']['securitySchemes']['oauth2']['flows'];

        $this->assertSame(['clientCredentials'], array_keys($flows));
        $this->assertSame('/'.Router::getRoutes()->getByName('api.oauth.token')?->uri(), $flows['clientCredentials']['tokenUrl']);
        $this->assertEqualsCanonicalizing(app(ApiScopes::class)->values(), array_keys($flows['clientCredentials']['scopes']));

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            $required = array_values(array_filter(array_map(
                fn (string $middleware) => str_starts_with($middleware, RequireApiScope::class.':')
                    ? substr($middleware, strlen(RequireApiScope::class.':'))
                    : null,
                $route->gatherMiddleware(),
            )));

            foreach ($this->methodsOf($route) as $method) {
                $operation = $this->description()['paths']['/'.$route->uri()][$method];

                $this->assertSame([['oauth2' => $required]], $operation['security'], strtoupper($method)." /{$route->uri()}");
            }
        }
    }

    public function test_the_described_query_parameters_are_the_ones_each_list_accepts()
    {
        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            foreach ($this->methodsOf($route) as $method) {
                $operation = $this->description()['paths']['/'.$route->uri()][$method];
                $described = collect([...$this->description()['paths']['/'.$route->uri()]['parameters'] ?? [], ...$operation['parameters'] ?? []])
                    ->map($this->resolved(...))
                    ->where('in', 'query')
                    ->pluck('name')
                    ->all();
                $request = $method === 'get' ? $this->formRequestOf($route) : null;

                $this->assertEqualsCanonicalizing($request === null ? [] : array_keys($request->rules()), $described, strtoupper($method)." /{$route->uri()}");
            }
        }
    }

    /**
     * A body's fields are the ones its form request checks, with the same required fields and the same limits.
     */
    public function test_the_described_body_fields_are_the_ones_each_write_accepts()
    {
        $writes = 0;

        foreach (Router::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($this->methodsOf($route), ['get']) as $method) {
                if (! str_starts_with($route->uri(), 'api/v1/')) {
                    continue;
                }

                $where = strtoupper($method)." /{$route->uri()}";
                $body = $this->bodySchemaOf($this->description()['paths']['/'.$route->uri()][$method]);
                $rules = Arr::where($this->formRequestOf($route)?->rules() ?? [], fn ($rule, string $field) => ! str_contains($field, '.'));

                $this->assertFalse($body['additionalProperties'], $where);
                $this->assertEqualsCanonicalizing(array_keys($rules), array_keys($body['properties']), $where);
                $this->assertEqualsCanonicalizing(
                    $method !== 'patch' ? array_keys(array_filter($rules, fn (array $fieldRules) => in_array('required', $fieldRules, true))) : [],
                    $body['required'],
                    $where,
                );
                foreach ($rules as $field => $fieldRules) {
                    $max = collect($fieldRules)->first(fn ($rule) => is_string($rule) && str_starts_with($rule, 'max:'));
                    $property = $body['properties'][$field];

                    $this->assertSame(
                        $max === null ? null : (int) substr($max, 4),
                        $property['maxLength'] ?? $property['maxItems'] ?? $property['maximum'] ?? collect($property['oneOf'] ?? [])->max('maximum'),
                        "{$where}: the limit of {$field}",
                    );
                }
                $writes++;
            }
        }

        $this->assertGreaterThan(0, $writes);
    }

    public function test_the_described_values_of_each_enum_are_the_apps()
    {
        $schemas = $this->description()['components']['schemas'];

        foreach (self::ENUMS as $schema => $enum) {
            $this->assertSame(
                array_map(fn (BackedEnum $case) => $case->value, $enum::cases()),
                $schemas[$schema]['enum'],
                "The values of {$schema}",
            );
        }
    }

    public function test_the_description_is_a_valid_openapi_document()
    {
        $openApi = Reader::readFromYamlFile(base_path(self::DESCRIPTION));

        $this->assertTrue($openApi->validate(), implode("\n", $openApi->getErrors()));
        $this->assertSame('3.1.0', $openApi->openapi);
    }

    public function test_the_examples_in_the_description_match_their_schemas()
    {
        $openApi = Reader::readFromYamlFile(base_path(self::DESCRIPTION));
        $examples = 0;

        foreach ($this->schemasWithExamples($openApi) as $where => [$schema, $example]) {
            try {
                (new SchemaValidator(SchemaValidator::VALIDATE_AS_RESPONSE))->validate($example, $schema);
            } catch (SchemaMismatch $mismatch) {
                $this->fail("The example of {$where} doesn't match its schema: {$mismatch->getMessage()}");
            }
            $examples++;
        }

        $this->assertGreaterThan(10, $examples);
    }

    /**
     * The check is only as good as the description is strict, so this makes sure it notices a field
     * too many, a missing field, a null where none may be and a wrong type.
     */
    public function test_answers_that_drift_from_the_description_are_caught()
    {
        $response = $this->getJson(route('api.v1.suppliers.show', Supplier::factory()->create()), $this->headersFor(['suppliers:read']))->assertOk();
        $supplier = $response->json('data');
        $this->assertDescribed($response, '/api/v1/suppliers/{supplier}');

        foreach ([
            'a field too many' => [...$supplier, 'notes' => 'Internal'],
            'a nested field too many' => [...$supplier, 'address' => [...$supplier['address'], 'country' => 'FI']],
            'a missing field' => array_diff_key($supplier, ['vat_number' => true]),
            'null where none may be' => [...$supplier, 'name' => null],
            'a wrong type' => [...$supplier, 'id' => (string) $supplier['id']],
            'an unknown value' => [...$supplier, 'risk_level' => 'unknown'],
        ] as $drift => $data) {
            $drifted = new JsonResponse(['data' => $data], 200, $response->headers->all());

            try {
                $this->validator()->validate($drifted, '/api/v1/suppliers/{supplier}', 'get');
                $this->fail("The description let {$drift} through.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A request the server refuses must not match the description either, so a system that follows it is never refused
     * for the shape of its body.
     */
    public function test_requests_that_drift_from_the_description_are_caught()
    {
        foreach ([
            'a field the API never sets' => ['name' => 'Example Ltd', 'country_code' => 'FI', 'status' => 'blocked'],
            'a missing required field' => ['name' => 'Example Ltd'],
            'null where none may be' => ['name' => null, 'country_code' => 'FI'],
            'a wrong type' => ['name' => 'Example Ltd', 'country_code' => 'FI', 'category_ids' => ['4']],
            'too long' => ['name' => str_repeat('a', 256), 'country_code' => 'FI'],
            'an unknown value' => ['name' => 'Example Ltd', 'country_code' => 'FI', 'currency_code' => 'XYZ'],
        ] as $drift => $body) {
            try {
                $this->validator()->validate($this->describedRequest('POST', '/api/v1/suppliers', $body), '/api/v1/suppliers', 'post');
                $this->fail("The description let {$drift} through.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_described_token_lifetime_counts_the_seconds_left()
    {
        $client = $this->createApiClient();
        $answer = $this->requestToken($client->id, $client->plainSecret)->assertOk();
        $lifetime = ApiServiceProvider::ACCESS_TOKEN_MINUTES * 60;

        // A second that passes while the token is made is already gone from the answer.
        foreach ([$lifetime, $lifetime - 1, $lifetime - 5] as $secondsLeft) {
            $this->assertDescribed($this->withSecondsLeft($answer, $secondsLeft), '/api/oauth/token', 'post');
        }

        foreach ([$lifetime + 1, 0] as $secondsLeft) {
            try {
                $this->validator()->validate($this->withSecondsLeft($answer, $secondsLeft)->baseResponse, '/api/oauth/token', 'post');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);

                continue;
            }

            $this->fail("The description let a token with {$secondsLeft} seconds left through.");
        }
    }

    public function test_token_answers_are_described()
    {
        $client = $this->createApiClient(['suppliers:read', 'projects:read']);
        $path = '/api/oauth/token';

        $this->assertDescribed($this->requestToken($client->id, $client->plainSecret)->assertOk(), $path, 'post');
        $this->assertDescribed($this->requestToken($client->id, $client->plainSecret, ['scope' => 'projects:read'])->assertOk(), $path, 'post');
        $this->assertDescribed(
            $this->withBasicAuth($client->id, (string) $client->plainSecret)->post(route('api.oauth.token'), ['grant_type' => 'client_credentials'])->assertOk(),
            $path,
            'post',
        );
        $this->flushHeaders();

        $this->assertDescribed($this->requestToken($client->id, null)->assertBadRequest(), $path, 'post');
        $this->assertDescribed($this->requestToken($client->id, $client->plainSecret, ['grant_type' => 'password'])->assertBadRequest(), $path, 'post');
        $this->assertDescribed($this->requestToken($client->id, $client->plainSecret, ['scope' => 'everything'])->assertBadRequest(), $path, 'post');
        $this->assertDescribed($this->requestToken($client->id, 'wrong-secret')->assertUnauthorized(), $path, 'post');

        for ($attempt = 1; $attempt < GuardTokenEndpoint::MAX_FAILURES; $attempt++) {
            $this->requestToken($client->id, 'wrong-secret');
        }
        $this->assertDescribed(
            $this->requestToken($client->id, $client->plainSecret)->assertTooManyRequests()->assertJsonPath('error', 'too_many_attempts'),
            $path,
            'post',
        );

        // Past the limit of 30 token requests a minute from one address.
        do {
            $response = $this->requestToken($client->id, $client->plainSecret);
        } while ($response->json('error') === 'too_many_attempts');
        $this->assertDescribed($response->assertTooManyRequests()->assertJsonMissingPath('error'), $path, 'post');
    }

    public function test_supplier_answers_are_described()
    {
        $headers = $this->headersFor(['suppliers:read']);
        $full = Supplier::factory()->active()->create(['latest_rating_score' => 4.25]);
        $full->categories()->attach(Category::factory()->count(2)->create());
        $empty = Supplier::factory()->archived()->create([
            'supplier_number' => null, 'business_id' => null, 'vat_number' => null, 'street_address' => null,
            'postal_code' => null, 'city' => null, 'website' => null, 'email' => null, 'phone' => null,
            'payment_terms' => null, 'currency_code' => null, 'delivery_term' => null, 'delivery_place' => null,
        ]);
        Supplier::factory()->create();

        $firstPage = $this->getJson(route('api.v1.suppliers.index', ['per_page' => 2, 'include_archived' => 'true']), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, '/api/v1/suppliers');
        $this->assertDescribed(
            $this->getJson(route('api.v1.suppliers.index', ['per_page' => 2, 'include_archived' => 'true', 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            '/api/v1/suppliers',
        );
        $this->assertDescribed($this->getJson(route('api.v1.suppliers.show', $full), $headers)->assertOk(), '/api/v1/suppliers/{supplier}');
        $this->assertDescribed($this->getJson(route('api.v1.suppliers.show', $empty), $headers)->assertOk(), '/api/v1/suppliers/{supplier}');

        $this->assertDescribed($this->getJson(route('api.v1.suppliers.index', ['status' => 'nope', 'per_page' => 0]), $headers)->assertUnprocessable(), '/api/v1/suppliers');
        $this->assertDescribed($this->getJson(route('api.v1.suppliers.show', 999999), $headers)->assertNotFound(), '/api/v1/suppliers/{supplier}');
        $this->assertDescribed($this->getJson('/api/v1/suppliers/not-a-number', $headers)->assertNotFound(), '/api/v1/suppliers/{supplier}');

        $this->assertRefusalsDescribed(['/api/v1/suppliers' => route('api.v1.suppliers.index'), '/api/v1/suppliers/{supplier}' => route('api.v1.suppliers.show', $full)], ['projects:read']);
    }

    public function test_supplier_write_answers_are_described()
    {
        $headers = $this->headersFor(['suppliers:read', 'suppliers:write']);
        $categories = Category::factory()->count(2)->create()->modelKeys();
        $taken = Supplier::factory()->create(['supplier_number' => 'S-1']);
        $archived = Supplier::factory()->archived()->create();
        $suppliers = '/api/v1/suppliers';
        $supplier = '/api/v1/suppliers/{supplier}';

        $full = $this->sendDescribed('POST', $suppliers, route('api.v1.suppliers.store'), [
            'name' => 'Example Fasteners Ltd', 'supplier_number' => 'S-1001', 'country_code' => 'fi', 'business_id' => '1234567-1',
            'vat_number' => 'FI12345671', 'street_address' => 'Example Street 1', 'postal_code' => '00100', 'city' => 'Helsinki',
            'website' => 'fasteners.example.com', 'email' => 'sales@fasteners.example.com', 'phone' => '+358 40 000 0000',
            'payment_terms' => '30 days net', 'currency_code' => 'EUR', 'delivery_term' => 'DAP', 'delivery_place' => 'Helsinki',
            'category_ids' => $categories,
        ], $headers)->assertCreated();
        $this->assertDescribed($full, $suppliers, 'post');
        $bare = $this->sendDescribed('POST', $suppliers, route('api.v1.suppliers.store'), ['name' => 'Bare Ltd', 'country_code' => 'SE'], $headers)->assertCreated();
        $this->assertDescribed($bare, $suppliers, 'post');

        $url = route('api.v1.suppliers.update', $full->json('data.id'));
        $this->assertDescribed($this->sendDescribed('PATCH', $supplier, $url, ['payment_terms' => '45 days net', 'email' => null, 'category_ids' => []], $headers)->assertOk(), $supplier, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $supplier, $url, [], $headers)->assertOk(), $supplier, 'patch');

        $this->assertDescribed($this->postJson(route('api.v1.suppliers.store'), ['name' => 'Again', 'country_code' => 'FI', 'supplier_number' => 'S-1', 'status' => 'blocked'], $headers)->assertUnprocessable(), $suppliers, 'post');
        $this->assertDescribed($this->patchJson($url, ['supplier_number' => $taken->supplier_number, 'notes' => 'Internal'], $headers)->assertUnprocessable(), $supplier, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.suppliers.update', 999999), ['city' => 'Turku'], $headers)->assertNotFound(), $supplier, 'patch');
        $this->assertDescribed($this->patchJson('/api/v1/suppliers/not-a-number', ['city' => 'Turku'], $headers)->assertNotFound(), $supplier, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.suppliers.update', $archived), ['city' => 'Turku'], $headers)->assertConflict(), $supplier, 'patch');

        // Reading alone is not enough to write.
        $this->assertRefusalsDescribed(
            [$suppliers => route('api.v1.suppliers.store'), $supplier => $url],
            ['suppliers:read', 'projects:read'],
            [$suppliers => 'post', $supplier => 'patch'],
        );
    }

    public function test_project_answers_are_described()
    {
        $project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100', 'description' => 'Grid connection']);
        $bare = Project::factory()->create();
        $hidden = Project::factory()->create();
        $client = $this->createApiClient(['projects:read']);
        app(ProjectApiAccess::class)->replace($client, [$project->id, $bare->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        [$parent, $child, $empty, $cancelled] = $this->packagesIn($project);

        $firstPage = $this->getJson(route('api.v1.projects.index', ['per_page' => 1]), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, '/api/v1/projects');
        $this->assertDescribed($this->getJson(route('api.v1.projects.index'), $headers)->assertOk()->assertJsonCount(2, 'data'), '/api/v1/projects');
        $this->assertDescribed($this->getJson(route('api.v1.projects.show', $project), $headers)->assertOk(), '/api/v1/projects/{project}');
        $this->assertDescribed($this->getJson(route('api.v1.projects.show', $bare), $headers)->assertOk(), '/api/v1/projects/{project}');

        $packages = '/api/v1/projects/{project}/packages';
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', [$project, 'per_page' => 2]), $headers)->assertOk(), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', $project), $headers)->assertOk()->assertJsonCount(4, 'data'), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', [$project, 'status' => 'cancelled']), $headers)->assertOk(), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', [$project, 'external_reference' => 'PR-1']), $headers)->assertOk(), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', $bare), $headers)->assertOk()->assertJsonCount(0, 'data'), $packages);

        $package = '/api/v1/projects/{project}/packages/{package}';
        foreach ([$parent, $child, $empty, $cancelled] as $each) {
            $this->assertDescribed($this->getJson(route('api.v1.projects.packages.show', [$project, $each]), $headers)->assertOk(), $package);
        }

        $this->assertDescribed($this->getJson(route('api.v1.projects.index', ['per_page' => 500]), $headers)->assertUnprocessable(), '/api/v1/projects');
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', [$project, 'status' => 'nope']), $headers)->assertUnprocessable(), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.show', $hidden), $headers)->assertNotFound(), '/api/v1/projects/{project}');
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.index', $hidden), $headers)->assertNotFound(), $packages);
        $this->assertDescribed($this->getJson(route('api.v1.projects.packages.show', [$bare, $parent]), $headers)->assertNotFound(), $package);

        $this->assertRefusalsDescribed([
            '/api/v1/projects' => route('api.v1.projects.index'),
            '/api/v1/projects/{project}' => route('api.v1.projects.show', $project),
            $packages => route('api.v1.projects.packages.index', $project),
            $package => route('api.v1.projects.packages.show', [$project, $parent]),
        ], ['suppliers:read']);
    }

    public function test_package_write_answers_are_described()
    {
        $project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100']);
        $hidden = Project::factory()->create();
        $client = $this->createApiClient(['projects:read', 'projects:write']);
        app(ProjectApiAccess::class)->replace($client, [$project->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        [$parent, $child, $empty, $cancelled] = $this->packagesIn($project);
        $package = '/api/v1/projects/{project}/packages/{package}';
        $milestones = $package.'/milestones';
        $url = route('api.v1.projects.packages.update', [$project, $child]);
        $datesUrl = route('api.v1.projects.packages.milestones.update', [$project, $child]);
        $ids = $project->milestones()->pluck('id')->all();
        $packages = '/api/v1/projects/{project}/packages';
        $addUrl = route('api.v1.projects.packages.store', $project);

        $this->assertDescribed($this->sendDescribed('POST', $packages, $addUrl, [
            'title' => 'Windings', 'external_reference' => 'PR-2', 'parent_id' => $parent->id, 'category_id' => null, 'description' => 'Copper',
            'status' => 'planned', 'purchase_type' => 'material', 'quantity' => 2.125, 'unit' => 'pcs',
        ], $headers)->assertCreated(), $packages, 'post');
        $this->assertDescribed($this->sendDescribed('POST', $packages, $addUrl, ['title' => 'Crane', 'external_reference' => 'PR-3', 'category_id' => $child->category_id], $headers)->assertCreated(), $packages, 'post');
        $this->assertDescribed($this->postJson($addUrl, ['external_reference' => 'PR-3', 'notes' => 'Internal'], $headers)->assertUnprocessable(), $packages, 'post');
        $this->assertDescribed($this->postJson(route('api.v1.projects.packages.store', $hidden), [], $headers)->assertNotFound(), $packages, 'post');
        $this->assertDescribed($this->postJson($addUrl, ['title' => 'Part', 'external_reference' => 'PR-4', 'parent_id' => $cancelled->id], $headers)->assertConflict(), $packages, 'post');

        $this->assertDescribed($this->sendDescribed('PATCH', $package, $url, [
            'title' => 'Core T1', 'description' => null, 'category_id' => $child->category_id, 'status' => 'tendering',
            'purchase_type' => 'material', 'quantity' => 2.125, 'unit' => 'pcs', 'external_reference' => 'PR-1',
        ], $headers)->assertOk(), $package, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $package, $url, [], $headers)->assertOk(), $package, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $milestones, $datesUrl, ['milestones' => [
            ['milestone_id' => $ids[1], 'planned_date' => '2027-01-10', 'forecast_date' => null, 'actual_date' => null, 'lead_days' => 14],
            ['milestone_id' => $ids[2]],
        ]], $headers)->assertOk(), $milestones, 'patch');

        $this->assertDescribed($this->patchJson($url, ['title' => '', 'status' => 'closed', 'notes' => 'Internal'], $headers)->assertUnprocessable(), $package, 'patch');
        $this->assertDescribed($this->patchJson($datesUrl, ['milestones' => [['milestone_id' => 0]]], $headers)->assertUnprocessable(), $milestones, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.packages.update', [$hidden, $child]), [], $headers)->assertNotFound(), $package, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.packages.milestones.update', [$hidden, $child]), [], $headers)->assertNotFound(), $milestones, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.packages.update', [$project, $cancelled]), [], $headers)->assertConflict(), $package, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.packages.milestones.update', [$project, $cancelled]), [], $headers)->assertConflict(), $milestones, 'patch');

        // Reading alone is not enough to write.
        $this->assertRefusalsDescribed(
            [$packages => $addUrl, $package => $url, $milestones => $datesUrl],
            ['projects:read'],
            [$packages => 'post', $package => 'patch', $milestones => 'patch'],
        );
    }

    public function test_answers_to_changing_many_packages_are_described()
    {
        $project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100']);
        $hidden = Project::factory()->create();
        $client = $this->createApiClient(['projects:read', 'projects:write']);
        app(ProjectApiAccess::class)->replace($client, [$project->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        [, $child, $empty, $cancelled] = $this->packagesIn($project);
        $packages = '/api/v1/projects/{project}/packages';
        $url = route('api.v1.projects.packages.update-many', $project);
        $ids = $project->milestones()->pluck('id')->all();

        $this->assertDescribed($this->sendDescribed('PATCH', $packages, $url, ['packages' => [
            ['id' => $empty->id],
            [
                'id' => $child->id, 'title' => 'Core T2', 'description' => null, 'category_id' => $child->category_id, 'status' => 'ordered',
                'purchase_type' => null, 'quantity' => 2.5, 'unit' => null, 'external_reference' => 'PR-1',
                'milestones' => [['milestone_id' => $ids[1], 'forecast_date' => '2027-01-20']],
            ],
        ]], $headers)->assertOk()->assertJsonCount(2, 'data'), $packages, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $packages, $url, [], $headers)->assertOk(), $packages, 'patch');
        $this->assertDescribed($this->patchJson($url, ['packages' => [['id' => 0, 'notes' => 'Internal'], 'x']], $headers)->assertUnprocessable(), $packages, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.packages.update-many', $hidden), [], $headers)->assertNotFound(), $packages, 'patch');
        $this->assertDescribed($this->patchJson($url, ['packages' => [['id' => $cancelled->id]]], $headers)->assertConflict(), $packages, 'patch');
        $this->assertRefusalsDescribed([$packages => $url], ['projects:read'], [$packages => 'patch']);
    }

    /** Many packages at once take, for each, what the addresses for one package take. */
    public function test_a_row_of_many_packages_is_described_with_the_fields_of_one_package()
    {
        $schemas = $this->description()['components']['schemas'];
        $row = $schemas['PackageChange']['properties'];

        $this->assertSame($schemas['PackageFields']['properties'], Arr::except($row, ['id', 'milestones']));
        $this->assertSame($schemas['PackageMilestoneChanges']['properties']['milestones'], $row['milestones']);
        $this->assertStringContainsString(' '.ChangePackagesRequest::MAX_MILESTONE_ROWS.' rows ', $schemas['PackageChanges']['properties']['packages']['description']);
    }

    /** The statuses a system may set are all but the finished ones, which only people set. */
    public function test_the_described_statuses_a_package_can_be_given_are_the_unfinished_ones()
    {
        foreach (['PackageFields', 'NewPackage'] as $schema) {
            $this->assertSame(
                array_values(array_map(fn (PackageStatus $status) => $status->value, array_filter(PackageStatus::cases(), fn (PackageStatus $status) => ! $status->isFinished()))),
                $this->description()['components']['schemas'][$schema]['properties']['status']['enum'],
            );
        }
    }

    public function test_contract_answers_are_described()
    {
        $headers = $this->headersFor(['contracts:read']);
        $full = Contract::factory()->autoRenewing(12, 90)->create(['contract_number' => 'C-2026-001', 'notes' => 'Internal']);
        $empty = Contract::factory()->for(Supplier::factory()->archived()->state(['supplier_number' => null]))->create([
            'contract_number' => null, 'status' => ContractStatus::Draft, 'starts_on' => null, 'ends_on' => null,
            'value' => null, 'currency_code' => null, 'value_period' => null,
        ]);
        Contract::factory()->endsInDays(-5)->create();
        $contracts = '/api/v1/contracts';
        $contract = '/api/v1/contracts/{contract}';

        $firstPage = $this->getJson(route('api.v1.contracts.index', ['per_page' => 2, 'include_archived' => 'true']), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, $contracts);
        $this->assertDescribed(
            $this->getJson(route('api.v1.contracts.index', ['per_page' => 2, 'include_archived' => 'true', 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            $contracts,
        );
        foreach ([
            ['status' => 'draft', 'include_archived' => '1'],
            ['supplier_id' => $full->supplier_id, 'contract_type_id' => $full->contract_type_id, 'updated_since' => now()->subDay()->toIso8601String()],
            ['action_by_before' => now()->toDateString()],
            ['status' => 'terminated'],
        ] as $filters) {
            $this->assertDescribed($this->getJson(route('api.v1.contracts.index', $filters), $headers)->assertOk(), $contracts);
        }
        $this->assertDescribed($this->getJson(route('api.v1.contracts.show', $full->id), $headers)->assertOk()->assertJsonPath('data.health', 'active'), $contract);
        $this->assertDescribed($this->getJson(route('api.v1.contracts.show', $empty->id), $headers)->assertOk()->assertJsonPath('data.action_by', null), $contract);
        $this->assertDescribed($this->getJson(route('api.v1.contract-types.index'), $headers)->assertOk(), '/api/v1/contract-types');

        $this->assertDescribed($this->getJson(route('api.v1.contracts.index', ['status' => 'expired', 'action_by_before' => 'soon', 'per_page' => 0]), $headers)->assertUnprocessable(), $contracts);
        $this->assertDescribed($this->getJson(route('api.v1.contracts.show', 999999), $headers)->assertNotFound(), $contract);
        $this->assertDescribed($this->getJson('/api/v1/contracts/not-a-number', $headers)->assertNotFound(), $contract);

        $this->assertRefusalsDescribed([
            $contracts => route('api.v1.contracts.index'),
            $contract => route('api.v1.contracts.show', $full->id),
            '/api/v1/contract-types' => route('api.v1.contract-types.index'),
        ], ['suppliers:read', 'certificates:read']);
    }

    public function test_certificate_answers_are_described()
    {
        $headers = $this->headersFor(['certificates:read']);
        $type = CertificateType::factory()->required()->create(['name' => 'ISO 9001']);
        $full = Certificate::factory()->for(Supplier::factory()->active())->for($type, 'type')->create(['reference' => 'CERT-2026-0042']);
        $full->forceFill(['file_path' => 'companies/1/certificates/stored.pdf', 'file_name' => 'iso9001.pdf', 'file_mime_type' => 'application/pdf', 'file_size' => 183204])->save();
        $empty = Certificate::factory()->for(Supplier::factory()->archived()->state(['supplier_number' => null]))->create([
            'reference' => null, 'issued_on' => null, 'expires_on' => null,
        ]);
        Certificate::factory()->expired()->create();
        Supplier::factory()->active()->count(3)->create();
        $certificates = '/api/v1/certificates';
        $certificate = '/api/v1/certificates/{certificate}';
        $missing = '/api/v1/missing-certificates';

        $firstPage = $this->getJson(route('api.v1.certificates.index', ['per_page' => 2, 'include_archived' => 'true']), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, $certificates);
        $this->assertDescribed(
            $this->getJson(route('api.v1.certificates.index', ['per_page' => 2, 'include_archived' => 'true', 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            $certificates,
        );
        foreach ([
            ['status' => 'expired'],
            ['supplier_id' => $full->supplier_id, 'certificate_type_id' => $type->id, 'updated_since' => now()->subDay()->toIso8601String()],
            ['expires_before' => today()->addYears(2)->toDateString(), 'status' => 'valid'],
            ['status' => 'expiring_soon'],
        ] as $filters) {
            $this->assertDescribed($this->getJson(route('api.v1.certificates.index', $filters), $headers)->assertOk(), $certificates);
        }
        $this->assertDescribed($this->getJson(route('api.v1.certificates.show', $full), $headers)->assertOk()->assertJsonPath('data.file.size', 183204), $certificate);
        $this->assertDescribed($this->getJson(route('api.v1.certificates.show', $empty), $headers)->assertOk()->assertJsonPath('data.file', null), $certificate);
        $this->assertDescribed($this->getJson(route('api.v1.certificate-types.index'), $headers)->assertOk(), '/api/v1/certificate-types');

        $missingPage = $this->getJson(route('api.v1.missing-certificates.index', ['per_page' => 2]), $headers)->assertOk();
        $this->assertNotNull($missingPage->json('next_cursor'));
        $this->assertDescribed($missingPage, $missing);
        $this->assertDescribed($this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => $type->id, 'cursor' => $missingPage->json('next_cursor')]), $headers)->assertOk(), $missing);
        $type->update(['is_required' => false]);
        $this->assertDescribed($this->getJson(route('api.v1.missing-certificates.index'), $headers)->assertOk()->assertJsonCount(0, 'data'), $missing);

        $this->assertDescribed($this->getJson(route('api.v1.certificates.index', ['status' => 'nope', 'expires_before' => 'soon', 'per_page' => 0]), $headers)->assertUnprocessable(), $certificates);
        $this->assertDescribed($this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => 'abc']), $headers)->assertUnprocessable(), $missing);
        $this->assertDescribed($this->getJson(route('api.v1.certificates.show', 999999), $headers)->assertNotFound(), $certificate);
        $this->assertDescribed($this->getJson('/api/v1/certificates/not-a-number', $headers)->assertNotFound(), $certificate);

        $this->assertRefusalsDescribed([
            $certificates => route('api.v1.certificates.index'),
            $certificate => route('api.v1.certificates.show', $full),
            '/api/v1/certificate-types' => route('api.v1.certificate-types.index'),
            $missing => route('api.v1.missing-certificates.index'),
        ], ['suppliers:read', 'contracts:read']);
    }

    public function test_certificate_write_answers_are_described()
    {
        $headers = $this->headersFor(['certificates:read', 'certificates:write']);
        $supplier = Supplier::factory()->active()->create();
        $type = CertificateType::factory()->create();
        $ofArchived = Certificate::factory()->for(Supplier::factory()->archived())->for($type, 'type')->create();
        $certificates = '/api/v1/certificates';
        $certificate = '/api/v1/certificates/{certificate}';
        $store = route('api.v1.certificates.store');
        $bare = ['supplier_id' => $supplier->id, 'certificate_type_id' => $type->id];
        $full = [...$bare, 'reference' => 'CERT-2026-0042', 'issued_on' => '2026-01-15', 'expires_on' => '2029-01-14'];

        $added = $this->sendDescribed('POST', $certificates, $store, $full, $headers)->assertCreated();
        $this->assertDescribed($added, $certificates, 'post');
        $this->assertDescribed($this->sendDescribed('POST', $certificates, $store, $bare, $headers)->assertCreated(), $certificates, 'post');
        $url = route('api.v1.certificates.update', $added->json('data.id'));
        $this->assertDescribed($this->sendDescribed('PATCH', $certificate, $url, ['certificate_type_id' => $type->id, 'reference' => null, 'issued_on' => null, 'expires_on' => '2032-01-14'], $headers)->assertOk(), $certificate, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $certificate, $url, [], $headers)->assertOk(), $certificate, 'patch');

        $this->assertDescribed($this->postJson($store, ['supplier_id' => 0, 'file' => 'x'], $headers)->assertUnprocessable(), $certificates, 'post');
        $this->assertDescribed($this->postJson($store, [...$bare, 'supplier_id' => $ofArchived->supplier_id], $headers)->assertConflict(), $certificates, 'post');
        $this->assertDescribed($this->patchJson($url, ['expires_on' => 'soon', 'supplier_id' => $supplier->id], $headers)->assertUnprocessable(), $certificate, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.certificates.update', $ofArchived), ['reference' => 'X'], $headers)->assertConflict(), $certificate, 'patch');
        $this->assertDescribed($this->patchJson(route('api.v1.certificates.update', 999999), [], $headers)->assertNotFound(), $certificate, 'patch');

        // Reading alone is not enough to write.
        $this->assertRefusalsDescribed([$certificates => $store, $certificate => $url], ['certificates:read'], [$certificates => 'post', $certificate => 'patch']);
    }

    public function test_rating_answers_are_described()
    {
        $headers = $this->headersFor(['ratings:read']);
        [$quality, $delivery, $retired] = RatingCriterion::query()->orderBy('id')->get()->all();
        $retired->forceFill(['weight' => 0, 'retired_at' => now()])->save();
        $full = SupplierRating::factory()->create(['rated_on' => '2026-09-15', 'overall_score' => '3.75', 'comment' => 'Internal']);
        $full->scores()->createMany([['rating_criterion_id' => $quality->id, 'score' => 4], ['rating_criterion_id' => $delivery->id, 'score' => 3]]);
        $archived = SupplierRating::factory()->for(Supplier::factory()->archived()->state(['supplier_number' => null]))->create(['overall_score' => '5.00']);
        $archived->scores()->create(['rating_criterion_id' => $retired->id, 'score' => 5]);
        SupplierRating::factory()->create();
        $ratings = '/api/v1/ratings';
        $rating = '/api/v1/ratings/{rating}';

        $firstPage = $this->getJson(route('api.v1.ratings.index', ['per_page' => 2, 'include_archived' => 'true']), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, $ratings);
        $this->assertDescribed(
            $this->getJson(route('api.v1.ratings.index', ['per_page' => 2, 'include_archived' => 'true', 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            $ratings,
        );
        foreach ([
            ['supplier_id' => $full->supplier_id, 'updated_since' => now()->subDay()->toIso8601String()],
            ['rated_since' => '2026-09-15', 'include_archived' => '1'],
            ['rated_since' => '2099-01-01'],
        ] as $filters) {
            $this->assertDescribed($this->getJson(route('api.v1.ratings.index', $filters), $headers)->assertOk(), $ratings);
        }
        $this->assertDescribed($this->getJson(route('api.v1.ratings.show', $full->id), $headers)->assertOk()->assertJsonCount(2, 'data.scores'), $rating);
        $this->assertDescribed($this->getJson(route('api.v1.ratings.show', $archived->id), $headers)->assertOk()->assertJsonPath('data.supplier.supplier_number', null), $rating);
        $this->assertDescribed($this->getJson(route('api.v1.rating-criteria.index'), $headers)->assertOk()->assertJsonPath('data.1.retired', true), '/api/v1/rating-criteria');

        $this->assertDescribed($this->getJson(route('api.v1.ratings.index', ['rated_since' => 'soon', 'supplier_id' => 0, 'per_page' => 0]), $headers)->assertUnprocessable(), $ratings);
        $this->assertDescribed($this->getJson(route('api.v1.ratings.show', 999999), $headers)->assertNotFound(), $rating);
        $this->assertDescribed($this->getJson('/api/v1/ratings/not-a-number', $headers)->assertNotFound(), $rating);

        $this->assertRefusalsDescribed([
            $ratings => route('api.v1.ratings.index'),
            $rating => route('api.v1.ratings.show', $full->id),
            '/api/v1/rating-criteria' => route('api.v1.rating-criteria.index'),
        ], ['suppliers:read', 'contracts:read']);
    }

    public function test_spend_answers_are_described()
    {
        $headers = $this->headersFor(['spend:read']);
        $full = SupplierSpend::factory()->for(Supplier::factory()->active())->create(['year' => 2025, 'amount' => '9999999999999.99', 'currency_code' => Currency::Sek]);
        SupplierSpend::factory()->for(Supplier::factory()->archived()->state(['supplier_number' => null]))->create(['year' => 2024, 'amount' => '0']);
        SupplierSpend::factory()->create(['year' => 2024]);
        $spend = '/api/v1/spend';

        $firstPage = $this->getJson(route('api.v1.spend.index', ['per_page' => 2, 'include_archived' => 'true']), $headers)
            ->assertOk()->assertJsonPath('data.0.amount', '9999999999999.99')->assertJsonPath('data.1.amount', '0.00');
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, $spend);
        $this->assertDescribed(
            $this->getJson(route('api.v1.spend.index', ['per_page' => 2, 'include_archived' => 'true', 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            $spend,
        );
        foreach ([
            ['supplier_id' => $full->supplier_id, 'updated_since' => now()->subDay()->toIso8601String()],
            ['year' => 2024, 'include_archived' => '1'],
            ['year' => 2100],
        ] as $filters) {
            $this->assertDescribed($this->getJson(route('api.v1.spend.index', $filters), $headers)->assertOk(), $spend);
        }

        $this->assertDescribed($this->getJson(route('api.v1.spend.index', ['year' => 1999, 'supplier_id' => 0, 'per_page' => 0]), $headers)->assertUnprocessable(), $spend);

        // Restricted: every other scope together is still refused.
        $this->assertRefusalsDescribed([$spend => route('api.v1.spend.index')], array_values(array_diff(app(ApiScopes::class)->values(), ['spend:read'])));
    }

    public function test_spend_write_answers_are_described()
    {
        $headers = $this->headersFor(['spend:read', 'spend:write']);
        $supplier = Supplier::factory()->active()->create();
        $archived = Supplier::factory()->archived()->create();
        $path = '/api/v1/suppliers/{supplier}/spend/{year}';
        $url = route('api.v1.suppliers.spend.update', [$supplier, 2025]);

        $this->assertDescribed($this->sendDescribed('PUT', $path, $url, ['amount' => 1234.56, 'currency_code' => 'EUR'], $headers)->assertCreated(), $path, 'put');
        foreach (['9999999999998.99', 0, '0.5'] as $amount) {
            $this->assertDescribed($this->sendDescribed('PUT', $path, $url, ['amount' => $amount, 'currency_code' => 'SEK'], $headers)->assertOk(), $path, 'put');
        }

        foreach (['1234,56', -1, '1.234', '+5', '5.', '.5', '-0'] as $amount) {
            try {
                $this->validator()->validate($this->describedRequest('PUT', $url, ['amount' => $amount, 'currency_code' => 'EUR']), $path, 'put');
                $this->fail('The description let the amount '.json_encode($amount).' through.');
            } catch (ValidationException) {
                $this->assertDescribed($this->putJson($url, ['amount' => $amount, 'currency_code' => 'EUR'], $headers)->assertUnprocessable(), $path, 'put');
            }
        }
        $this->assertDescribed($this->putJson(route('api.v1.suppliers.spend.update', [$supplier, 1999]), ['amount' => 1, 'currency_code' => 'EUR'], $headers)->assertUnprocessable(), $path, 'put');
        $this->assertDescribed($this->putJson(route('api.v1.suppliers.spend.update', [$archived, 2025]), ['amount' => 1, 'currency_code' => 'EUR'], $headers)->assertConflict(), $path, 'put');
        $this->assertDescribed($this->putJson(route('api.v1.suppliers.spend.update', [999999, 2025]), [], $headers)->assertNotFound(), $path, 'put');

        // Reading alone is not enough to write.
        $this->assertRefusalsDescribed([$path => $url], ['spend:read'], [$path => 'put']);
    }

    public function test_package_supplier_answers_are_described()
    {
        $project = Project::factory()->create();
        $bare = Project::factory()->create();
        $hidden = Project::factory()->create();
        $client = $this->createApiClient(['projects:read', 'suppliers:read']);
        app(ProjectApiAccess::class)->replace($client, [$project->id, $bare->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        $package = Package::factory()->for($project)->create();
        $cancelled = Package::factory()->for($project)->create(['status' => PackageStatus::Cancelled]);
        $chosen = PackageSupplier::factory()->for($package)->for(Supplier::factory()->active())->chosen()->create(['note' => 'Internal']);
        PackageSupplier::factory()->for($package)->for(Supplier::factory()->archived()->state(['supplier_number' => null]))->create(['status' => QuoteStatus::Declined]);
        PackageSupplier::factory()->for($cancelled)->create(['status' => QuoteStatus::OfferReceived]);
        $path = '/api/v1/projects/{project}/package-suppliers';

        $firstPage = $this->getJson(route('api.v1.projects.package-suppliers.index', [$project, 'per_page' => 2]), $headers)->assertOk();
        $this->assertNotNull($firstPage->json('next_cursor'));
        $this->assertDescribed($firstPage, $path);
        $this->assertDescribed(
            $this->getJson(route('api.v1.projects.package-suppliers.index', [$project, 'per_page' => 2, 'cursor' => $firstPage->json('next_cursor')]), $headers)
                ->assertOk()->assertJsonPath('next_cursor', null),
            $path,
        );
        foreach ([
            ['package_id' => $package->id, 'status' => 'declined'],
            ['supplier_id' => $chosen->supplier_id, 'updated_since' => now()->subDay()->toIso8601String()],
            ['package_id' => $cancelled->id],
        ] as $filters) {
            $this->assertDescribed($this->getJson(route('api.v1.projects.package-suppliers.index', [$project, ...$filters]), $headers)->assertOk(), $path);
        }
        $this->assertDescribed($this->getJson(route('api.v1.projects.package-suppliers.index', $bare), $headers)->assertOk()->assertJsonCount(0, 'data'), $path);

        $this->assertDescribed($this->getJson(route('api.v1.projects.package-suppliers.index', [$project, 'status' => 'won', 'per_page' => 0]), $headers)->assertUnprocessable(), $path);
        $this->assertDescribed($this->getJson(route('api.v1.projects.package-suppliers.index', $hidden), $headers)->assertNotFound(), $path);
        $this->assertDescribed($this->getJson('/api/v1/projects/not-a-number/package-suppliers', $headers)->assertNotFound(), $path);

        // Each of the two scopes alone is refused; the refusals helper then checks the rest with the other one.
        $this->assertDescribed($this->getJson(route('api.v1.projects.package-suppliers.index', $project), $this->headersFor(['projects:read']))->assertForbidden(), $path);
        $this->assertRefusalsDescribed([$path => route('api.v1.projects.package-suppliers.index', $project)], ['suppliers:read']);
    }

    public function test_package_supplier_write_answers_are_described()
    {
        $project = Project::factory()->create();
        $hidden = Project::factory()->create();
        $scopes = ['projects:read', 'suppliers:read', 'projects:write'];
        $client = $this->createApiClient($scopes);
        app(ProjectApiAccess::class)->replace($client, [$project->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
        $package = Package::factory()->for($project)->create();
        $cancelled = Package::factory()->for($project)->create(['status' => PackageStatus::Cancelled]);
        $onCancelled = PackageSupplier::factory()->for($cancelled)->create();
        [$first, $second] = Supplier::factory()->active()->count(2)->create()->all();
        $list = '/api/v1/projects/{project}/package-suppliers';
        $entry = $list.'/{packageSupplier}';
        $addUrl = route('api.v1.projects.package-suppliers.store', $project);

        $added = $this->sendDescribed('POST', $list, $addUrl, ['package_id' => $package->id, 'supplier_id' => $first->id, 'status' => 'chosen'], $headers)->assertCreated();
        $this->assertDescribed($added, $list, 'post');
        $this->assertDescribed($this->sendDescribed('POST', $list, $addUrl, ['package_id' => $package->id, 'supplier_id' => $second->id], $headers)->assertCreated(), $list, 'post');
        $url = route('api.v1.projects.package-suppliers.update', [$project, $added->json('data.id')]);
        $this->assertDescribed($this->sendDescribed('PATCH', $entry, $url, ['status' => 'declined'], $headers)->assertOk(), $entry, 'patch');
        $this->assertDescribed($this->sendDescribed('PATCH', $entry, $url, [], $headers)->assertOk(), $entry, 'patch');

        $this->assertDescribed($this->postJson($addUrl, ['package_id' => $package->id, 'supplier_id' => $first->id, 'note' => 'Internal'], $headers)->assertUnprocessable(), $list, 'post');
        $this->assertDescribed($this->patchJson($url, ['status' => 'won'], $headers)->assertUnprocessable(), $entry, 'patch');
        $this->assertDescribed($this->postJson(route('api.v1.projects.package-suppliers.store', $hidden), [], $headers)->assertNotFound(), $list, 'post');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.package-suppliers.update', [$project, 999999]), [], $headers)->assertNotFound(), $entry, 'patch');
        $this->assertDescribed($this->postJson($addUrl, ['package_id' => $cancelled->id, 'supplier_id' => $first->id], $headers)->assertConflict(), $list, 'post');
        $this->assertDescribed($this->patchJson(route('api.v1.projects.package-suppliers.update', [$project, $onCancelled]), [], $headers)->assertConflict(), $entry, 'patch');

        // Any two of the three scopes are not enough; the refusals helper then checks the rest with two of them.
        foreach ($scopes as $missing) {
            $withoutOne = $this->headersFor(array_values(array_diff($scopes, [$missing])));
            $this->assertDescribed($this->postJson($addUrl, [], $withoutOne)->assertForbidden(), $list, 'post');
            $this->assertDescribed($this->patchJson($url, [], $withoutOne)->assertForbidden(), $entry, 'patch');
        }
        $this->assertRefusalsDescribed([$list => $addUrl, $entry => $url], ['projects:read', 'suppliers:read'], [$list => 'post', $entry => 'patch']);
    }

    public function test_category_answers_are_described()
    {
        $headers = $this->headersFor(['suppliers:read']);
        $this->assertDescribed($this->getJson(route('api.v1.categories.index'), $headers)->assertOk()->assertJsonCount(0, 'data'), '/api/v1/categories');

        Category::factory()->count(2)->create();
        $this->assertDescribed($this->getJson(route('api.v1.categories.index'), $headers)->assertOk()->assertJsonCount(2, 'data'), '/api/v1/categories');

        $this->assertRefusalsDescribed(['/api/v1/categories' => route('api.v1.categories.index')], ['contracts:read']);
    }

    /**
     * A sub-package with dates, quantity and a hand flag, its parent, one with nothing filled in, and a cancelled one.
     *
     * @return list<Package>
     */
    private function packagesIn(Project $project): array
    {
        $category = ProjectCategory::factory()->for($project)->create(['code' => 'ELE', 'name' => 'Electrical']);
        $create = app(CreatePackage::class);
        $parent = $create->handle($project->fresh(), 'Transformer', $category);
        $child = $create->handle($project->fresh(), 'Core', $category, $parent);
        $empty = $create->handle($project->fresh(), 'Cables', null);
        $cancelled = $create->handle($project->fresh(), 'Old pump', $category);

        $child->forceFill([
            'description' => 'Oil-filled', 'status' => PackageStatus::Ordered, 'purchase_type' => PurchaseType::Equipment,
            'quantity' => '2.5', 'unit' => 'pcs', 'risk_flag_reason' => 'Strike at the factory', 'risk_flagged_at' => now(),
        ])->save();
        $cancelled->forceFill(['status' => PackageStatus::Cancelled])->save();

        $milestones = $project->milestones()->orderBy('position')->get();
        foreach ([$parent, $child, $cancelled] as $package) {
            PackageMilestone::factory()->for($package)->for($milestones[0])->create(['actual_date' => now()->subDays(20)->toDateString()]);
            PackageMilestone::factory()->for($package)->for($milestones[3])->create(['planned_date' => now()->subDays(3)->toDateString(), 'lead_days' => 30]);
            PackageMilestone::factory()->for($package)->for($milestones->firstWhere('is_need_date', true))
                ->create(['planned_date' => now()->addDays(40)->toDateString(), 'forecast_date' => now()->addDays(50)->toDateString(), 'lead_days' => 14]);
        }

        return [$parent, $child, $empty, $cancelled];
    }

    /**
     * No token, a token without the scope, and too many requests.
     *
     * @param  array<string, string>  $urls  url by described path
     * @param  list<string>  $otherScopes  scopes that don't open these urls
     * @param  array<string, string>  $methods  method by described path, when not GET
     */
    private function assertRefusalsDescribed(array $urls, array $otherScopes, array $methods = []): void
    {
        $withoutScope = $this->headersFor($otherScopes);

        foreach ($urls as $path => $url) {
            $method = $methods[$path] ?? 'get';
            $this->assertDescribed($this->json($method, $url)->assertUnauthorized(), $path, $method);
            $this->assertDescribed($this->json($method, $url, [], ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized(), $path, $method);
            $this->assertDescribed($this->json($method, $url, [], $withoutScope)->assertForbidden(), $path, $method);
        }

        // The real limit is 120 a minute; one keeps the test quick, and the answer is the same.
        RateLimiter::for('api', fn () => Limit::perMinute(1)->by('api-description-test'));
        $limited = $this->headersFor($otherScopes);

        foreach ($urls as $path => $url) {
            $method = $methods[$path] ?? 'get';
            RateLimiter::clear(md5('api'.'api-description-test'));
            $this->json($method, $url, [], $limited);
            $this->assertDescribed($this->json($method, $url, [], $limited)->assertTooManyRequests(), $path, $method);
        }
    }

    /**
     * Checks the request against the description before sending it.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function sendDescribed(string $method, string $path, string $url, array $body, array $headers): TestResponse
    {
        try {
            $this->validator()->validate($this->describedRequest($method, $url, $body), $path, strtolower($method));
        } catch (ValidationException $exception) {
            $this->fail(sprintf("The request %s %s doesn't match %s: %s\n%s", $method, $path, self::DESCRIPTION, $exception->getMessage(), json_encode($body)));
        }
        $this->addToAssertionCount(1);

        return $this->json($method, $url, $body, $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function describedRequest(string $method, string $url, array $body): Request
    {
        return Request::create($url, $method, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer token'], content: (string) json_encode((object) $body));
    }

    /**
     * @return list<string>
     */
    private function methodsOf(Route $route): array
    {
        return array_values(array_map(strtolower(...), array_diff($route->methods(), ['HEAD'])));
    }

    /**
     * The JSON body's schema, with the schemas it is made of (allOf) put together.
     *
     * @param  array<string, mixed>  $operation
     * @return array{additionalProperties: bool, properties: array<string, array<string, mixed>>, required: list<string>}
     */
    private function bodySchemaOf(array $operation): array
    {
        $schema = $this->resolved($operation['requestBody']['content']['application/json']['schema']);
        $parts = array_map($this->resolved(...), $schema['allOf'] ?? [$schema]);

        return [
            'additionalProperties' => collect($parts)->contains(fn (array $part) => ($part['additionalProperties'] ?? true) === false) === true ? false : true,
            'properties' => array_merge(...array_map(fn (array $part) => $part['properties'] ?? [], $parts)),
            'required' => array_merge(...array_map(fn (array $part) => $part['required'] ?? [], $parts)),
        ];
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function headersFor(array $scopes): array
    {
        return ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient($scopes))];
    }

    /**
     * @param  TestResponse<Response>  $answer
     * @return TestResponse<Response>
     */
    private function withSecondsLeft(TestResponse $answer, int $secondsLeft): TestResponse
    {
        $response = clone $answer->baseResponse;
        $response->setContent((string) json_encode([...$answer->json(), 'expires_in' => $secondsLeft]));

        return new TestResponse($response);
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertDescribed(TestResponse $response, string $path, string $method = 'get'): void
    {
        try {
            $this->validator()->validate($response->baseResponse, $path, $method);
        } catch (ValidationException $exception) {
            $this->fail(sprintf(
                "The %d answer of %s %s doesn't match %s: %s\n%s",
                $response->getStatusCode(), strtoupper($method), $path, self::DESCRIPTION,
                $exception->getMessage(), $response->getContent(),
            ));
        }

        $this->addToAssertionCount(1);
    }

    private function validator(): ValidatorInterface
    {
        return self::$validator ??= ValidatorBuilder::fromYamlFile(base_path(self::DESCRIPTION))->getValidator();
    }

    /**
     * @return array<string, mixed>
     */
    private function description(): array
    {
        return self::$parsed ??= Yaml::parseFile(base_path(self::DESCRIPTION));
    }

    /**
     * The form request a route's controller method takes, which lists every query parameter it accepts.
     */
    private function formRequestOf(Route $route): ?FormRequest
    {
        // A single-action controller's action name is its class alone.
        [$controller, $method] = explode('@', $route->getActionName().'@__invoke');

        foreach ((new ReflectionMethod($controller, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)) {
                return new ($type->getName());
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function resolved(array $item): array
    {
        if (! isset($item['$ref'])) {
            return $item;
        }

        return Arr::get($this->description(), str_replace('/', '.', substr($item['$ref'], strlen('#/'))));
    }

    /**
     * @return list<string>
     */
    private function describedOperations(): array
    {
        $operations = [];

        foreach ($this->description()['paths'] as $path => $item) {
            foreach (array_intersect(array_keys($item), self::HTTP_METHODS) as $method) {
                $operations[] = strtoupper($method).' '.$path;
            }
        }
        sort($operations);

        return $operations;
    }

    /**
     * @return iterable<string, array{Schema, mixed}>
     */
    private function schemasWithExamples(OpenApi $openApi): iterable
    {
        foreach ($openApi->components->schemas ?? [] as $name => $schema) {
            if ($schema instanceof Schema && $schema->example !== null) {
                yield "schema {$name}" => [$schema, $schema->example];
            }
        }

        foreach ($openApi->paths ?? [] as $path => $item) {
            foreach ($item->getOperations() as $method => $operation) {
                foreach ($operation->responses ?? [] as $status => $response) {
                    foreach ($response->content ?? [] as $type => $media) {
                        if ($media->example !== null && $media->schema instanceof Schema) {
                            yield "{$method} {$path} {$status} {$type}" => [$media->schema, $media->example];
                        }
                    }
                }
            }
        }
    }
}
