<?php

namespace Tests\Feature\Ppr\Api;

use App\Api\ApiScopes;
use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Models\Project;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * An API client with "Read projects" reads only the projects an admin picked for it.
 */
class ProjectApiAccessTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ProjectApiAccess $access;

    protected function setUp(): void
    {
        parent::setUp();

        $this->access = app(ProjectApiAccess::class);
    }

    public function test_an_admin_can_pick_from_every_project_of_the_open_company_by_code()
    {
        $second = Project::factory()->create(['code' => 'P200', 'name' => 'Wind farm']);
        $first = Project::factory()->create(['code' => 'P100', 'name' => 'Substation']);
        $this->inAnotherCompany(fn () => Project::factory()->create(['code' => 'X1']));

        $this->assertSame([
            ['id' => $first->id, 'label' => 'P100 Substation'],
            ['id' => $second->id, 'label' => 'P200 Wind farm'],
        ], $this->access->options());
    }

    public function test_a_client_reads_only_the_projects_picked_for_it()
    {
        [$picked, $other] = Project::factory()->count(2)->create();
        $client = $this->createApiClient(['projects:read']);
        $otherClient = $this->createApiClient(['projects:read']);

        $this->access->replace($client, [$picked->id]);
        $this->access->replace($otherClient, [$other->id]);

        $this->assertSame([$picked->id], Project::query()->readableByApiClient($client)->pluck('id')->all());
    }

    public function test_picking_again_replaces_the_earlier_choice()
    {
        [$first, $second, $third] = Project::factory()->count(3)->create();
        $client = $this->createApiClient(['projects:read']);

        $this->access->replace($client, [$first->id, $second->id]);
        $this->access->replace($client, [$second->id, $third->id]);

        $this->assertEqualsCanonicalizing([$second->id, $third->id], Project::query()->readableByApiClient($client)->pluck('id')->all());

        $this->access->replace($client, []);

        $this->assertSame([], Project::query()->readableByApiClient($client)->pluck('id')->all());
    }

    public function test_the_picked_projects_of_many_clients_are_read_with_one_query()
    {
        [$first, $second] = Project::factory()->count(2)->create();
        $client = $this->createApiClient(['projects:read']);
        $otherClient = $this->createApiClient(['projects:read']);
        $clientWithout = $this->createApiClient();
        $this->access->replace($client, [$second->id, $first->id]);
        $this->access->replace($otherClient, [$second->id]);

        DB::enableQueryLog();
        $chosen = $this->access->chosenFor(collect([$client, $otherClient, $clientWithout]));

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame([
            $client->id => [$first->id, $second->id],
            $otherClient->id => [$second->id],
            $clientWithout->id => [],
        ], $chosen);
    }

    public function test_the_audit_log_names_projects_by_code_and_name()
    {
        $project = Project::factory()->create(['code' => 'P100', 'name' => 'Substation']);

        $this->assertSame(['P100 Substation'], $this->access->labels([$project->id]));
        $this->assertSame([], $this->access->labels([]));
    }

    public function test_only_the_open_companys_projects_can_be_picked()
    {
        $own = Project::factory()->create();
        $theirs = $this->inAnotherCompany(fn () => Project::factory()->create());

        $this->assertTrue(Validator::make(['id' => $own->id], ['id' => $this->access->rules()])->passes());
        $this->assertFalse(Validator::make(['id' => $theirs->id], ['id' => $this->access->rules()])->passes());
        $this->assertFalse(Validator::make(['id' => 'abc'], ['id' => $this->access->rules()])->passes());
        $this->assertFalse(Validator::make(['id' => PHP_INT_MAX], ['id' => $this->access->rules()])->passes());
    }

    /**
     * The registered scope lives as long as the app, while the open company is renewed for every request and
     * job, so the check must read the company that is open now.
     */
    public function test_the_check_follows_the_company_open_now_when_the_app_is_reused()
    {
        app()->forgetScopedInstances();
        $this->enterCompany(Company::factory()->create());
        $now = Project::factory()->create();

        $rules = app(ApiScopes::class)->find(ProjectApiAccess::SCOPE)?->records?->rules() ?? [];

        $this->assertTrue(Validator::make(['id' => $now->id], ['id' => $rules])->passes());
    }

    public function test_the_database_refuses_to_link_a_client_to_another_companys_project()
    {
        $client = $this->createApiClient(['projects:read']);
        $theirs = $this->inAnotherCompany(fn () => Project::factory()->create());

        $this->expectException(QueryException::class);

        DB::table('api_client_projects')->insert(['api_client_id' => $client->id, 'project_id' => $theirs->id]);
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function inAnotherCompany(callable $callback): mixed
    {
        return app(CurrentCompany::class)->runAs(Company::factory()->create(), $callback);
    }
}
