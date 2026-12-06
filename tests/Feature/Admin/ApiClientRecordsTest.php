<?php

namespace Tests\Feature\Admin;

use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Models\Project;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * An admin picks the records a scope is limited to in the API client dialog (README "API for other systems"),
 * such as the projects a client may read. Core handles them through ApiScopeRecords; "Read projects" is the
 * scope that has records today.
 */
class ApiClientRecordsTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private User $admin;

    private ProjectApiAccess $projects;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->projects = app(ProjectApiAccess::class);
    }

    public function test_an_admin_gives_a_new_client_the_projects_it_may_read()
    {
        [$first, $second] = Project::factory()->count(2)->create();
        Project::factory()->create();

        $this->asConfirmedAdmin()
            ->post(route('admin.api-clients.store'), $this->input(['projects:read'], [$second->id, $first->id]))
            ->assertSessionHasNoErrors();

        $client = ApiClient::sole();
        $this->assertSame(['projects:read'], $client->scopes);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $this->pickedFor($client));
    }

    public function test_the_page_offers_the_open_companys_projects_and_shows_each_clients_picks()
    {
        $second = Project::factory()->create(['code' => 'P200', 'name' => 'Wind farm']);
        $first = Project::factory()->create(['code' => 'P100', 'name' => 'Substation']);
        app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Project::factory()->create(['code' => 'X1']));
        $client = $this->createApiClient(['suppliers:read', 'projects:read']);
        $this->projects->replace($client, [$second->id]);

        $this->asConfirmedAdmin()
            ->get(route('admin.api-clients.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scopes', fn ($scopes) => collect($scopes)->firstWhere('value', 'suppliers:read')['records'] === null
                    && collect($scopes)->firstWhere('value', 'projects:read')['records'] === [
                        'key' => 'projects',
                        'label' => 'Projects',
                        'options' => [
                            ['id' => $first->id, 'label' => 'P100 Substation'],
                            ['id' => $second->id, 'label' => 'P200 Wind farm'],
                        ],
                    ])
                ->where('apiClients.0.records', ['projects' => [$second->id]]));
    }

    public function test_saving_again_replaces_the_picked_projects_without_ending_the_clients_tokens()
    {
        [$first, $second, $third] = Project::factory()->count(3)->create();
        $client = $this->createApiClient(['projects:read']);
        $this->projects->replace($client, [$first->id, $second->id]);
        $token = $this->tokenOf($client);

        $this->asConfirmedAdmin()
            ->put(route('admin.api-clients.update', $client), $this->input(['projects:read'], [$second->id, $third->id]))
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([$second->id, $third->id], $this->pickedFor($client));
        // The API checks the picks on every request, so a token never reads a project taken away.
        $this->assertFalse(DB::table('oauth_access_tokens')->where('id', $token)->value('revoked'));
    }

    public function test_unticking_read_projects_clears_the_picks_and_ends_the_clients_tokens()
    {
        $project = Project::factory()->create();
        $client = $this->createApiClient(['suppliers:read', 'projects:read']);
        $this->projects->replace($client, [$project->id]);
        $token = $this->tokenOf($client);

        $this->asConfirmedAdmin()
            ->put(route('admin.api-clients.update', $client), $this->input(['suppliers:read'], [$project->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['suppliers:read'], $client->refresh()->scopes);
        $this->assertSame([], $this->pickedFor($client));
        $this->assertTrue(DB::table('oauth_access_tokens')->where('id', $token)->value('revoked'));
    }

    public function test_picks_sent_without_read_projects_are_not_kept()
    {
        $project = Project::factory()->create();

        $this->asConfirmedAdmin()
            ->post(route('admin.api-clients.store'), $this->input(['suppliers:read'], [$project->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->pickedFor(ApiClient::sole()));
    }

    public function test_read_projects_needs_at_least_one_project()
    {
        $client = $this->createApiClient(['projects:read']);
        $project = Project::factory()->create();
        $this->projects->replace($client, [$project->id]);

        $this->asConfirmedAdmin()
            ->post(route('admin.api-clients.store'), $this->input(['projects:read'], []))
            ->assertSessionHasErrors(['records.projects' => 'Pick at least one.']);
        $this->post(route('admin.api-clients.store'), $this->input(['projects:read']))
            ->assertSessionHasErrors('records.projects');
        $this->put(route('admin.api-clients.update', $client), $this->input(['projects:read'], []))
            ->assertSessionHasErrors('records.projects');

        $this->assertSame(1, ApiClient::count());
        $this->assertSame([$project->id], $this->pickedFor($client));
    }

    public function test_picked_projects_are_validated_and_nothing_is_stored_when_one_is_refused()
    {
        $own = Project::factory()->create();
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Project::factory()->create());
        $this->asConfirmedAdmin();

        foreach ([
            'another company\'s project' => [[$own->id, $theirs->id], 'records.projects.1'],
            'text' => [[$own->id, 'abc'], 'records.projects.1'],
            'a list' => [[[$own->id]], 'records.projects.0'],
            'a huge number' => [['99999999999999999999'], 'records.projects.0'],
            'the same project twice' => [[$own->id, $own->id], 'records.projects.0'],
            'too many' => [range(1, 1001), 'records.projects'],
        ] as [$picked, $errorField]) {
            $this->post(route('admin.api-clients.store'), $this->input(['projects:read'], $picked))
                ->assertSessionHasErrors($errorField);
        }

        $this->post(route('admin.api-clients.store'), [...$this->input(['projects:read']), 'records' => ['projects' => 'abc']])
            ->assertSessionHasErrors('records.projects');
        $this->post(route('admin.api-clients.store'), [...$this->input(['projects:read']), 'records' => 'abc'])
            ->assertSessionHasErrors('records');

        $this->assertSame(0, ApiClient::count());
        $this->assertSame(0, DB::table('api_client_projects')->count());
    }

    public function test_only_admins_can_pick_projects()
    {
        $project = Project::factory()->create();
        $client = $this->createApiClient(['projects:read']);

        foreach ([User::factory()->buyer()->create(), User::factory()->create()] as $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

            $this->post(route('admin.api-clients.store'), $this->input(['projects:read'], [$project->id]))->assertForbidden();
            $this->put(route('admin.api-clients.update', $client), $this->input(['projects:read'], [$project->id]))->assertForbidden();
        }

        $this->assertSame(1, ApiClient::count());
        $this->assertSame([], $this->pickedFor($client));
    }

    public function test_the_page_reads_the_picks_of_every_client_at_once()
    {
        $projects = Project::factory()->count(3)->create();
        $this->projects->replace($this->createApiClient(['projects:read']), [$projects[0]->id]);
        // The first visit also notes the company as the admin's last one.
        $this->asConfirmedAdmin()->get(route('admin.api-clients.index'))->assertOk();

        $few = $this->countQueries(fn () => $this->get(route('admin.api-clients.index'))->assertOk());

        foreach (range(1, 4) as $ignored) {
            $this->projects->replace($this->createApiClient(['projects:read']), $projects->pluck('id')->all());
        }
        $many = $this->countQueries(fn () => $this->get(route('admin.api-clients.index'))->assertOk());

        $this->assertSame($few, $many);
    }

    private function asConfirmedAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<mixed>|null  $projectIds  null sends no picks at all
     * @return array<string, mixed>
     */
    private function input(array $scopes, ?array $projectIds = null): array
    {
        return [
            'name' => 'ERP integration',
            'scopes' => $scopes,
            'responsible_user_id' => $this->admin->id,
            ...($projectIds === null ? [] : ['records' => ['projects' => $projectIds]]),
        ];
    }

    /**
     * @return list<int>
     */
    private function pickedFor(ApiClient $client): array
    {
        return $this->projects->chosenFor(collect([$client]))[$client->id];
    }

    /**
     * A token as Passport stores it; issuing one through the token endpoint isn't what these tests are about.
     */
    private function tokenOf(ApiClient $client): string
    {
        $id = bin2hex(random_bytes(40));
        DB::table('oauth_access_tokens')->insert([
            'id' => $id,
            'client_id' => $client->id,
            'scopes' => json_encode($client->scopes),
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addMinutes(15),
        ]);

        return $id;
    }

    private function countQueries(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
