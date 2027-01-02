<?php

namespace Tests\Feature\Admin;

use App\Api\ApiScopes;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class ApiClientManagementTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_only_admins_can_manage_api_clients()
    {
        $client = $this->createApiClient();

        foreach ([User::factory()->buyer()->create(), User::factory()->create()] as $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

            $this->get(route('admin.api-clients.index'))->assertForbidden();
            $this->post(route('admin.api-clients.store'), $this->validInput())->assertForbidden();
            $this->put(route('admin.api-clients.update', $client), $this->validInput())->assertForbidden();
            $this->post(route('admin.api-clients.secret.regenerate', $client))->assertForbidden();
            $this->post(route('admin.api-clients.revoke', $client))->assertForbidden();
        }

        $this->assertFalse($client->refresh()->revoked);
    }

    public function test_others_are_refused_before_being_asked_for_a_password()
    {
        $this->actingAs(User::factory()->create())->get(route('admin.api-clients.index'))->assertForbidden();
    }

    public function test_the_admin_must_have_confirmed_their_password_recently()
    {
        $this->actingAs($this->admin)
            ->get(route('admin.api-clients.index'))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($this->admin)
            ->post(route('admin.api-clients.store'), $this->validInput())
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(0, ApiClient::count());
    }

    public function test_the_page_lists_clients_without_their_secrets()
    {
        $client = $this->createApiClient();

        $this->asConfirmedAdmin()
            ->get(route('admin.api-clients.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/api-clients/Index')
                ->where('apiClients.0.id', $client->id)
                ->where('apiClients.0.scopes', ['suppliers:read'])
                ->missing('apiClients.0.secret')
                ->has('scopes', count(app(ApiScopes::class)->all())));
    }

    public function test_the_page_marks_the_scopes_that_give_restricted_data()
    {
        $this->asConfirmedAdmin()
            ->get(route('admin.api-clients.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scopes', fn ($scopes) => collect($scopes)->where('restricted', true)->pluck('value')->all() === ['contracts:read', 'spend:read', 'spend:write']));
    }

    public function test_creating_a_client_shows_its_secret_once_and_stores_a_hash()
    {
        $this->asConfirmedAdmin()
            ->post(route('admin.api-clients.store'), $this->validInput())
            ->assertSessionHasNoErrors();

        $client = ApiClient::sole();
        $shown = session(SessionKey::FLASH_DATA)['apiClientSecret'];

        $this->assertSame('ERP integration', $client->name);
        $this->assertSame(['suppliers:read'], $client->scopes);
        $this->assertSame([ApiClient::GRANT_TYPE], $client->grant_types);
        $this->assertSame($client->id, $shown['client_id']);
        $this->assertTrue(Hash::check($shown['secret'], $client->getRawOriginal('secret')));

        $this->get(route('admin.api-clients.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('flash.apiClientSecret'));
    }

    public function test_input_is_validated()
    {
        $deactivated = User::factory()->admin()->deactivated()->create();
        $viewer = User::factory()->create();

        $this->asConfirmedAdmin()->post(route('admin.api-clients.store'), $this->validInput(['name' => '']))->assertSessionHasErrors('name');
        $this->post(route('admin.api-clients.store'), $this->validInput(['scopes' => []]))->assertSessionHasErrors(['scopes' => 'Tick at least one kind of access.']);
        $this->post(route('admin.api-clients.store'), $this->validInput(['scopes' => ['*']]))->assertSessionHasErrors(['scopes.0' => 'Choose from the kinds of access listed.']);
        $this->post(route('admin.api-clients.store'), $this->validInput(['responsible_user_id' => $deactivated->id]))->assertSessionHasErrors('responsible_user_id');
        $this->post(route('admin.api-clients.store'), $this->validInput(['responsible_user_id' => $viewer->id]))->assertSessionHasErrors('responsible_user_id');

        $this->assertSame(0, ApiClient::count());
    }

    public function test_the_page_sends_the_scopes_each_scope_requires()
    {
        $this->asConfirmedAdmin()
            ->get(route('admin.api-clients.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scopes', fn ($scopes) => collect($scopes)->firstWhere('value', 'suppliers:write')['requires'] === ['suppliers:read']
                    && collect($scopes)->firstWhere('value', 'suppliers:read')['requires'] === []));
    }

    public function test_a_scope_is_refused_without_the_scopes_it_requires()
    {
        $this->asConfirmedAdmin()
            ->post(route('admin.api-clients.store'), $this->validInput(['scopes' => ['suppliers:write']]))
            ->assertSessionHasErrors(['scopes' => 'Write suppliers needs Read suppliers.']);

        $this->assertSame(0, ApiClient::count());

        $this->post(route('admin.api-clients.store'), $this->validInput(['scopes' => ['suppliers:write', 'suppliers:read']]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['suppliers:write', 'suppliers:read'], ApiClient::sole()->scopes);
    }

    public function test_a_required_scope_cannot_be_taken_away_while_a_scope_needing_it_stays()
    {
        $client = $this->createApiClient(['suppliers:read', 'suppliers:write']);

        $this->asConfirmedAdmin()
            ->put(route('admin.api-clients.update', $client), $this->validInput(['scopes' => ['suppliers:write']]))
            ->assertSessionHasErrors(['scopes' => 'Write suppliers needs Read suppliers.']);
        $this->assertSame(['suppliers:read', 'suppliers:write'], $client->refresh()->scopes);

        $this->put(route('admin.api-clients.update', $client), $this->validInput(['scopes' => ['suppliers:read']]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['suppliers:read'], $client->refresh()->scopes);
    }

    public function test_an_admin_can_edit_regenerate_and_revoke_a_client()
    {
        $client = $this->createApiClient();
        $oldHash = $client->getRawOriginal('secret');

        $this->asConfirmedAdmin()
            ->put(route('admin.api-clients.update', $client), $this->validInput(['name' => 'Reporting']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Reporting', $client->refresh()->name);

        $this->post(route('admin.api-clients.secret.regenerate', $client))->assertRedirect();
        $this->assertNotSame($oldHash, $client->refresh()->getRawOriginal('secret'));

        $this->post(route('admin.api-clients.revoke', $client))->assertRedirect();
        $this->assertTrue($client->refresh()->revoked);
    }

    public function test_a_revoked_client_cannot_be_changed_or_given_a_new_secret()
    {
        $client = $this->createApiClient();
        $client->update(['revoked' => true]);

        $this->asConfirmedAdmin()->put(route('admin.api-clients.update', $client), $this->validInput())->assertForbidden();
        $this->post(route('admin.api-clients.secret.regenerate', $client))->assertForbidden();
        $this->post(route('admin.api-clients.revoke', $client))->assertForbidden();
    }

    public function test_an_admin_sees_and_manages_only_their_own_companys_clients()
    {
        $ours = $this->createApiClient();
        $otherCompany = Company::factory()->create();
        $theirs = $this->createApiClient(company: $otherCompany);
        $theirHash = $theirs->getRawOriginal('secret');

        $this->asConfirmedAdmin()
            ->get(route('admin.api-clients.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('apiClients', 1)
                ->where('apiClients.0.id', $ours->id));

        foreach ([$this->company->slug, $otherCompany->slug] as $slug) {
            $this->put(route('admin.api-clients.update', ['company' => $slug, 'apiClient' => $theirs]), $this->validInput(['name' => 'Taken over']))->assertNotFound();
            $this->post(route('admin.api-clients.secret.regenerate', ['company' => $slug, 'apiClient' => $theirs]))->assertNotFound();
            $this->post(route('admin.api-clients.revoke', ['company' => $slug, 'apiClient' => $theirs]))->assertNotFound();
        }

        $theirs = ApiClient::query()->findOrFail($theirs->id);
        $this->assertSame('Test integration', $theirs->name);
        $this->assertSame($theirHash, $theirs->getRawOriginal('secret'));
        $this->assertFalse($theirs->revoked);
    }

    public function test_a_new_client_belongs_to_the_open_company()
    {
        $this->asConfirmedAdmin()->post(route('admin.api-clients.store'), $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame($this->company->id, ApiClient::sole()->company_id);
    }

    public function test_the_policy_refuses_another_companys_client()
    {
        $theirs = $this->createApiClient(company: Company::factory()->create());

        $this->assertFalse($this->admin->can('update', $theirs));
    }

    public function test_a_malformed_client_id_is_not_found()
    {
        $this->asConfirmedAdmin()->post("/{$this->company->slug}/admin/api-clients/not-a-uuid/revoke")->assertNotFound();
    }

    private function asConfirmedAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validInput(array $overrides = []): array
    {
        return [
            'name' => 'ERP integration',
            'scopes' => ['suppliers:read'],
            'responsible_user_id' => $this->admin->id,
            ...$overrides,
        ];
    }
}
