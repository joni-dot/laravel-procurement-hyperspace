<?php

namespace Tests\Feature\Sourcing\Api;

use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Http\Requests\Api\V1\ListPackageSuppliersRequest;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The suppliers asked for a quote on each package of a project picked for the client. The answer joins both
 * modules' data, so the client needs "Read projects" with the project picked AND "Read suppliers". The note
 * written about a supplier on a package is free text that stays inside the app; it is never even read.
 */
class PackageSupplierApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Project $project;

    private Package $package;

    private Supplier $supplier;

    private PackageSupplier $chosen;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        // Saving a package supplier queues the project's risk check, which these tests don't need.
        Queue::fake();
        $this->setUpPassportKeys();
        $this->project = Project::factory()->create();
        $this->package = Package::factory()->for($this->project)->create();
        $this->supplier = Supplier::factory()->active()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->chosen = PackageSupplier::factory()->for($this->package)->for($this->supplier)->chosen()->create(['note' => 'Internal: cheapest by far']);
        $this->headers = $this->headersFor([ProjectApiAccess::SCOPE, SrmApiScopes::SUPPLIERS_READ], picked: [$this->project]);
    }

    public function test_a_package_supplier_is_listed_with_only_the_listed_fields()
    {
        $response = $this->getJson($this->listUrl(), $this->headers)
            ->assertOk()
            ->assertExactJson([
                'data' => [[
                    'id' => $this->chosen->id,
                    'package_id' => $this->package->id,
                    'supplier' => ['id' => $this->supplier->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false],
                    'status' => 'chosen',
                    'created_at' => $this->chosen->created_at?->toIso8601String(),
                    'updated_at' => $this->chosen->updated_at?->toIso8601String(),
                ]],
                'next_cursor' => null,
            ]);

        $this->assertSame(['data', 'next_cursor'], array_keys($response->json()));
        $this->assertSame(['id', 'package_id', 'supplier', 'status', 'created_at', 'updated_at'], array_keys($response->json('data.0')));
    }

    public function test_the_note_never_appears_and_is_never_read_from_the_database()
    {
        DB::enableQueryLog();
        $body = (string) $this->getJson($this->listUrl(['status' => 'chosen', 'package_id' => $this->package->id]), $this->headers)->assertOk()->getContent();

        $this->assertStringNotContainsStringIgnoringCase('cheapest', $body);
        $this->assertStringNotContainsStringIgnoringCase('note', $body);

        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "package_suppliers"'));
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            $this->assertStringNotContainsString('note', $sql);
        }
    }

    /**
     * The package page keeps them, marked, so the API does too: a system syncing the list must see every link.
     */
    public function test_archived_and_blocked_suppliers_and_cancelled_and_closed_packages_are_included()
    {
        $cancelled = Package::factory()->for($this->project)->create(['status' => PackageStatus::Cancelled]);
        $closed = Package::factory()->for($this->project)->create(['status' => PackageStatus::Closed]);
        $archivedSupplier = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->archived())->create(['status' => QuoteStatus::Declined]);
        $blockedSupplier = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->state(['status' => SupplierStatus::Blocked]))->create();
        $onCancelled = PackageSupplier::factory()->for($cancelled)->for($this->supplier)->create(['status' => QuoteStatus::OfferReceived]);
        $onClosed = PackageSupplier::factory()->for($closed)->for($this->supplier)->chosen()->create();

        $response = $this->getJson($this->listUrl(), $this->headers)->assertOk();

        $this->assertSame(
            [$this->chosen->id, $archivedSupplier->id, $blockedSupplier->id, $onCancelled->id, $onClosed->id],
            $response->json('data.*.id'),
        );
        $this->assertTrue($response->json('data.1.supplier.archived'));
        $this->assertSame(['chosen', 'declined', 'asked', 'offer_received', 'chosen'], $response->json('data.*.status'));
    }

    public function test_only_the_projects_own_package_suppliers_are_listed()
    {
        $otherProject = Project::factory()->create();
        PackageSupplier::factory()->for(Package::factory()->for($otherProject))->for($this->supplier)->create();
        $headers = $this->headersFor([ProjectApiAccess::SCOPE, SrmApiScopes::SUPPLIERS_READ], picked: [$this->project, $otherProject]);

        $this->getJson($this->listUrl(), $headers)->assertOk()->assertJsonPath('data.*.id', [$this->chosen->id]);
    }

    public function test_the_list_filters_by_package_supplier_status_and_last_change()
    {
        $this->chosen->newQuery()->whereKey($this->chosen->id)->update(['updated_at' => now()->subDays(10)]);
        $other = Package::factory()->for($this->project)->create();
        $otherSupplier = Supplier::factory()->create();
        $asked = PackageSupplier::factory()->for($other)->for($otherSupplier)->create();
        $offer = PackageSupplier::factory()->for($this->package)->for($otherSupplier)->create(['status' => QuoteStatus::OfferReceived]);

        $this->assertListed(['package_id' => $other->id], [$asked]);
        $this->assertListed(['package_id' => $this->package->id], [$this->chosen, $offer]);
        $this->assertListed(['supplier_id' => $otherSupplier->id], [$asked, $offer]);
        $this->assertListed(['supplier_id' => $otherSupplier->id, 'package_id' => $this->package->id], [$offer]);
        $this->assertListed(['status' => 'chosen'], [$this->chosen]);
        $this->assertListed(['status' => 'declined'], []);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String()], [$asked, $offer]);
    }

    /**
     * Not an error and not that package's suppliers: the list only ever holds the picked project's.
     */
    public function test_a_package_of_another_project_gives_an_empty_list()
    {
        $notPicked = PackageSupplier::factory()->for(Package::factory())->for($this->supplier)->create();
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => PackageSupplier::factory()->create());

        $this->assertListed(['package_id' => $notPicked->package_id], []);
        $this->assertListed(['package_id' => $theirs->package_id], []);
        $this->assertListed(['supplier_id' => $theirs->supplier_id], []);
    }

    public function test_updated_since_counts_the_offset_the_system_sends()
    {
        $this->chosen->newQuery()->whereKey($this->chosen->id)->update(['updated_at' => '2026-11-01 09:00:00']);

        // 10:00 in Helsinki is 08:00 UTC, an hour before the change; 12:00 there is after it.
        $this->assertListed(['updated_since' => '2026-11-01T10:00:00+02:00'], [$this->chosen]);
        $this->assertListed(['updated_since' => '2026-11-01T12:00:00+02:00'], []);
        $this->getJson($this->listUrl(['updated_since' => '0000-01-01']), $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('updated_since');
    }

    public function test_invalid_filters_are_rejected()
    {
        $cursorOfAnotherKind = (new Cursor(['id' => 'not-a-number']))->encode();

        foreach ([
            ['package_id' => 'abc'], ['package_id' => '99999999999999999999999'], ['package_id' => 0], ['supplier_id' => 1.5],
            ['supplier_id' => '99999999999999999999999'], ['status' => 'won'], ['status' => ['chosen']], ['updated_since' => 'yesterday-ish'],
            ['per_page' => ListPackageSuppliersRequest::MAX_PER_PAGE + 1], ['per_page' => 0],
            ['cursor' => 'garbage'], ['cursor' => $cursorOfAnotherKind],
        ] as $query) {
            $this->getJson($this->listUrl($query), $this->headers)->assertUnprocessable();
        }
    }

    public function test_pages_follow_each_other_without_gaps_or_repeats()
    {
        $all = collect([$this->chosen, ...PackageSupplier::factory()->count(4)->for($this->package)->create()]);

        $first = $this->getJson($this->listUrl(['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson($this->listUrl(['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($all->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_the_list_uses_the_same_number_of_queries_for_any_page_size()
    {
        foreach (range(1, 20) as $count) {
            PackageSupplier::factory()->count(2)->for(Package::factory()->for($this->project))->create();
        }

        // The first call also records when the client was last used; counting starts after it.
        $this->getJson($this->listUrl(['per_page' => 1]), $this->headers)->assertOk();

        DB::enableQueryLog();
        $this->getJson($this->listUrl(['per_page' => 5]), $this->headers)->assertOk();
        $smallPage = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->getJson($this->listUrl(['per_page' => 41]), $this->headers)->assertOk()->assertJsonCount(41, 'data');

        $this->assertSame($smallPage, count(DB::getQueryLog()));
    }

    public function test_the_list_needs_a_token()
    {
        $this->getJson($this->listUrl())->assertUnauthorized();
        $this->getJson($this->listUrl(), ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
    }

    /**
     * The answer names suppliers, so "Read projects" with the project picked is not enough, and "Read suppliers"
     * alone gives no project.
     */
    public function test_a_client_with_only_one_of_the_two_scopes_is_forbidden()
    {
        foreach ([[ProjectApiAccess::SCOPE], [SrmApiScopes::SUPPLIERS_READ], [SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::CONTRACTS_READ, SrmApiScopes::SPEND_READ]] as $scopes) {
            $this->getJson($this->listUrl(), $this->headersFor($scopes, picked: [$this->project]))
                ->assertForbidden()
                ->assertJsonMissingPath('data');
        }
    }

    public function test_a_token_asked_with_only_one_of_the_scopes_is_forbidden_even_for_a_client_that_has_both()
    {
        $client = $this->createApiClient([ProjectApiAccess::SCOPE, SrmApiScopes::SUPPLIERS_READ]);
        app(ProjectApiAccess::class)->replace($client, [$this->project->id]);

        foreach ([ProjectApiAccess::SCOPE, SrmApiScopes::SUPPLIERS_READ] as $scope) {
            $this->getJson($this->listUrl(), ['Authorization' => 'Bearer '.$this->accessTokenFor($client, $scope)])->assertForbidden();
        }
    }

    /**
     * A project not picked for the client, another company's project, an unknown and an impossible id all look the same.
     */
    public function test_a_project_the_client_may_not_read_is_not_found()
    {
        $notPicked = Project::factory()->create();
        PackageSupplier::factory()->for(Package::factory()->for($notPicked))->create();
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => PackageSupplier::factory()->create()->package()->firstOrFail());

        foreach ([
            route('api.v1.projects.package-suppliers.index', $notPicked->id),
            route('api.v1.projects.package-suppliers.index', $theirs->project_id),
            route('api.v1.projects.package-suppliers.index', 999999),
            '/api/v1/projects/abc/package-suppliers',
            '/api/v1/projects/99999999999999999999999/package-suppliers',
            '/api/v1/projects/9223372036854775807/package-suppliers',
            '/api/v1/projects/-1/package-suppliers',
        ] as $url) {
            $this->getJson($url, $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function listUrl(array $query = []): string
    {
        return route('api.v1.projects.package-suppliers.index', ['project' => $this->project->id, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<PackageSupplier>  $packageSuppliers
     */
    private function assertListed(array $query, array $packageSuppliers): void
    {
        $this->getJson($this->listUrl($query), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (PackageSupplier $each) => $each->id, $packageSuppliers));
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<Project>  $picked
     * @return array<string, string>
     */
    private function headersFor(array $scopes, array $picked = []): array
    {
        $client = $this->createApiClient($scopes);
        app(ProjectApiAccess::class)->replace($client, array_map(fn (Project $project) => $project->id, $picked));

        return ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
    }
}
