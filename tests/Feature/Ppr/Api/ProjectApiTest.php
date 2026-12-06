<?php

namespace Tests\Feature\Ppr\Api;

use App\Actions\ApiClients\RevokeApiClient;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Srm\Api\SrmApiScopes;
use Illuminate\Pagination\Cursor;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Who reaches the project endpoints: only a client with "Read projects", and only for the projects an admin
 * picked for it. Everything else is "not found", the same as a project that doesn't exist.
 */
class ProjectApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Project $project;

    private Package $package;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100', 'name' => 'Substation']);
        $this->package = Package::factory()->for($this->project)->create();
        $this->client = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_a_picked_project_is_returned_with_only_the_listed_fields()
    {
        $this->project->update(['description' => 'Internal: budget is tight']);
        ProjectCategory::factory()->for($this->project)->create(['code' => 'MEC', 'name' => 'Mechanical']);
        $electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE', 'name' => 'Electrical']);
        $milestones = $this->project->milestones()->get();

        $response = $this->getJson(route('api.v1.projects.show', $this->project->id), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.id', $this->project->id)
            ->assertJsonPath('data.code', 'P100')
            ->assertJsonPath('data.name', 'Substation')
            ->assertJsonPath('data.description', 'Internal: budget is tight')
            ->assertJsonPath('data.risk_warnings', ['amber_days' => 7, 'red_days' => 0])
            ->assertJsonPath('data.milestones.*.id', $milestones->pluck('id')->all())
            ->assertJsonPath('data.milestones.0', [
                'id' => $milestones[0]->id, 'name' => 'Specification ready', 'position' => 0, 'is_need_date' => false,
            ])
            ->assertJsonPath('data.milestones.5.is_need_date', true)
            ->assertJsonPath('data.categories.0', ['id' => $electrical->id, 'code' => 'ELE', 'name' => 'Electrical'])
            ->assertJsonPath('data.categories.1.code', 'MEC')
            ->assertJsonPath('data.created_at', $this->project->created_at?->toIso8601String());

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame([
            'id', 'code', 'name', 'description', 'risk_warnings', 'milestones', 'categories', 'created_at', 'updated_at',
        ], array_keys($response->json('data')));
    }

    public function test_the_list_holds_only_the_picked_projects_in_id_order()
    {
        $second = Project::factory()->create();
        Project::factory()->create();
        app(ProjectApiAccess::class)->replace($this->client, [$second->id, $this->project->id]);

        $this->getJson(route('api.v1.projects.index'), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->project->id, $second->id])
            ->assertJsonPath('next_cursor', null);
    }

    public function test_pages_of_projects_follow_each_other_without_gaps_or_repeats()
    {
        $projects = collect([$this->project, ...Project::factory()->count(4)->create()]);
        app(ProjectApiAccess::class)->replace($this->client, $projects->pluck('id')->all());

        $first = $this->getJson(route('api.v1.projects.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.projects.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($projects->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_every_project_endpoint_needs_a_token()
    {
        foreach ($this->endpoints() as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_a_client_without_read_projects_is_forbidden_even_for_a_picked_project()
    {
        $supplierClient = $this->createApiClient([SrmApiScopes::SUPPLIERS_READ]);
        app(ProjectApiAccess::class)->replace($supplierClient, [$this->project->id]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($supplierClient)];

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_a_project_that_was_not_picked_is_not_found()
    {
        $other = Project::factory()->create();
        $otherPackage = Package::factory()->for($other)->create();

        $this->assertNotFoundAnswers([
            route('api.v1.projects.show', $other->id),
            route('api.v1.projects.packages.index', $other->id),
            route('api.v1.projects.packages.show', [$other->id, $otherPackage->id]),
        ]);
        $this->getJson(route('api.v1.projects.index'), $this->headers)->assertJsonPath('data.*.id', [$this->project->id]);
    }

    public function test_another_companys_project_is_not_found_even_when_their_client_picked_it()
    {
        $otherCompany = Company::factory()->create();
        [$theirs, $theirPackage] = app(CurrentCompany::class)->runAs($otherCompany, function () use ($otherCompany) {
            $project = Project::factory()->create();
            app(ProjectApiAccess::class)->replace($this->createApiClient([ProjectApiAccess::SCOPE], $otherCompany), [$project->id]);

            return [$project, Package::factory()->for($project)->create()];
        });

        $this->assertNotFoundAnswers([
            route('api.v1.projects.show', $theirs->id),
            route('api.v1.projects.packages.index', $theirs->id),
            route('api.v1.projects.packages.show', [$theirs->id, $theirPackage->id]),
            route('api.v1.projects.packages.show', [$this->project->id, $theirPackage->id]),
        ]);
    }

    public function test_a_package_of_another_project_is_not_found_under_a_picked_project()
    {
        $otherPicked = Project::factory()->create();
        $otherPackage = Package::factory()->for($otherPicked)->create();
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id, $otherPicked->id]);

        $this->assertNotFoundAnswers([route('api.v1.projects.packages.show', [$this->project->id, $otherPackage->id])]);
        $this->getJson(route('api.v1.projects.packages.show', [$otherPicked->id, $otherPackage->id]), $this->headers)->assertOk();
    }

    public function test_a_project_taken_away_is_not_found_at_once_with_the_same_token()
    {
        $this->getJson(route('api.v1.projects.show', $this->project->id), $this->headers)->assertOk();

        app(ProjectApiAccess::class)->replace($this->client, []);

        $this->assertNotFoundAnswers([
            route('api.v1.projects.show', $this->project->id),
            route('api.v1.projects.packages.index', $this->project->id),
            route('api.v1.projects.packages.show', [$this->project->id, $this->package->id]),
        ]);
        $this->getJson(route('api.v1.projects.index'), $this->headers)->assertOk()->assertJsonPath('data', []);
    }

    public function test_a_revoked_client_is_refused()
    {
        app(RevokeApiClient::class)->handle($this->client);
        $this->forgetRememberedClients();

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $this->headers)->assertUnauthorized();
        }
    }

    public function test_ids_that_cannot_exist_are_not_found()
    {
        $huge = '99999999999999999999999';

        $this->assertNotFoundAnswers([
            "/api/v1/projects/{$huge}",
            '/api/v1/projects/abc',
            "/api/v1/projects/{$huge}/packages",
            "/api/v1/projects/{$this->project->id}/packages/{$huge}",
            "/api/v1/projects/{$this->project->id}/packages/abc",
            '/api/v1/projects/9223372036854775807',
            route('api.v1.projects.show', 999999),
            route('api.v1.projects.packages.show', [$this->project->id, 999999]),
        ]);
    }

    public function test_invalid_paging_is_rejected()
    {
        $cursorOfAnotherKind = (new Cursor(['id' => 'not-a-number']))->encode();

        foreach ([['per_page' => 0], ['per_page' => 201], ['per_page' => 'many'], ['per_page' => [1]], ['cursor' => 'garbage'], ['cursor' => $cursorOfAnotherKind], ['cursor' => ['a']]] as $query) {
            $this->getJson(route('api.v1.projects.index', $query), $this->headers)->assertUnprocessable();
        }
    }

    /**
     * @return list<string>
     */
    private function endpoints(): array
    {
        return [
            route('api.v1.projects.index'),
            route('api.v1.projects.show', $this->project->id),
            route('api.v1.projects.packages.index', $this->project->id),
            route('api.v1.projects.packages.show', [$this->project->id, $this->package->id]),
        ];
    }

    /**
     * Every refusal looks exactly like an unknown id, so a client learns nothing about records it may not read.
     *
     * @param  list<string>  $urls
     */
    private function assertNotFoundAnswers(array $urls): void
    {
        foreach ($urls as $url) {
            $this->getJson($url, $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }
}
