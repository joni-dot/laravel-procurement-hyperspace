<?php

namespace Tests\Feature\Audit;

use App\Actions\ApiClients\CreateApiClient;
use App\Actions\ApiClients\RegenerateApiClientSecret;
use App\Actions\Companies\CreateCompany;
use App\Actions\Companies\InviteMember;
use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Auth\StrongSignIn;
use App\Enums\Role;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Project;
use App\Notifications\UserInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Core's records in the audit log (README "Audit log"): members, API clients and the company itself. Admins'
 * changes are theirs, the platform's read as "Platform", and nothing secret or personal is ever kept.
 */
class CoreAuditTest extends TestCase
{
    use RefreshDatabase;

    private const string NEW_PASSWORD = 'correct-horse-battery';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    }

    public function test_inviting_records_one_entry_by_the_admin_with_the_role_and_no_personal_data()
    {
        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), ['name' => 'Ville Viewer', 'email' => 'ville@example.com', 'role' => 'buyer'])
            ->assertSessionHasNoErrors();

        $membership = Membership::query()->where('known_email', 'ville@example.com')->sole();
        $entry = AuditEntry::query()->sole();
        $this->assertSame(
            ['core.membership', $membership->id, 'invited', 'user', $this->admin->id, null, ['role' => [null, 'buyer']]],
            [$entry->subject_type, $entry->subject_id, $entry->event, $entry->actor_type, $entry->actor_user_id, $entry->subject_label, $entry->changes],
        );
        $this->assertNoEntryContains('Ville', 'ville@example.com', $membership->invitation_token);

        $described = $this->describe($entry);
        $this->assertSame(['type' => 'Member', 'name' => 'Ville Viewer', 'url' => '/'.$this->company->slug.'/admin/users'], $described['subject']);
        $this->assertSame('Invited', $described['event']);
    }

    public function test_inviting_again_with_another_role_records_the_change_and_resending_records_its_own_event()
    {
        $membership = app(InviteMember::class)->handle($this->company, 'Ville Viewer', 'ville@example.com', Role::Viewer, $this->admin);
        $this->actingAs($this->admin)->post(route('admin.users.deactivate', $membership))->assertSessionHasNoErrors();
        $this->post(route('admin.users.store'), ['name' => 'Ville Viewer', 'email' => 'ville@example.com', 'role' => 'buyer'])
            ->assertSessionHasNoErrors();
        $this->post(route('admin.users.invitation.resend', $membership))->assertSessionHasNoErrors();

        $events = $this->eventsOf('core.membership');
        $this->assertSame(['invited', 'invitation_withdrawn', 'invited', 'invitation_sent'], array_column($events, 0));
        $this->assertSame([['role' => [null, 'viewer']], ['role' => ['viewer', 'buyer']], null], [$events[0][1], $events[2][1], $events[3][1]]);
        $this->assertSame(['deactivated_at'], array_keys($events[1][1] ?? []));
        $this->assertSame('Invitation sent again', $this->describe(AuditEntry::query()->latest('id')->first())['event']);
    }

    public function test_a_new_account_accepting_records_joined_by_the_person()
    {
        $membership = app(InviteMember::class)->handle($this->company, 'Nina New', 'nina@example.com', Role::Viewer, $this->admin);
        $link = Notification::sent($membership->user, UserInvitation::class)->last()->toMail($membership->user)->actionUrl;

        $this->post(route('invitation.store'), [
            'token' => basename($link),
            'name' => 'Nina Chosen',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();

        $joined = AuditEntry::query()->where('event', 'joined')->sole();
        $this->assertSame(['user', $membership->user_id, $membership->id], [$joined->actor_type, $joined->actor_user_id, $joined->subject_id]);
        $this->assertSame(['joined_at'], array_keys($joined->changes ?? []));
        // A member who joined is named by their account's own name, like everywhere else in the company.
        $this->assertSame(['type' => 'user', 'name' => 'Nina Chosen'], $this->describe($joined)['actor']);
    }

    public function test_joining_from_the_invitations_page_records_joined_in_that_company()
    {
        $other = Company::factory()->create();
        $person = User::factory()->withoutCompany()->create();
        $invitation = Membership::factory()->invited()->create(['company_id' => $other->id, 'user_id' => $person->id]);

        $this->actingAs($person)->post(route('invitations.accept', ['invitation' => $invitation->id]))->assertRedirect();

        $this->enterCompany($other);
        $entry = AuditEntry::query()->where('event', 'joined')->sole();
        $this->assertSame([$person->id, $invitation->id], [$entry->actor_user_id, $entry->subject_id]);
    }

    public function test_declining_records_it_without_naming_the_person()
    {
        $person = User::factory()->withoutCompany()->create(['name' => 'Account Own Name']);
        $invitation = Membership::factory()->invited()->create([
            'company_id' => $this->company->id, 'user_id' => $person->id, 'known_name' => 'Typed Name',
        ]);

        $this->actingAs($person)->post(route('invitations.decline', ['invitation' => $invitation->id]))->assertRedirect();
        $this->enterCompany($this->company);

        $entry = AuditEntry::query()->where('event', 'declined')->sole();
        $this->assertSame(['invited_person', null, $invitation->id], [$entry->actor_type, $entry->actor_user_id, $entry->subject_id]);
        $described = $this->describe($entry);
        // The invitation is gone, and the person never joined: no name of theirs is shown, least of all the account's.
        $this->assertSame(['type' => 'Member', 'name' => null, 'url' => '/'.$this->company->slug.'/admin/users'], $described['subject']);
        $this->assertSame(['type' => 'invited_person', 'name' => null], $described['actor']);
        $this->assertSame('Invitation declined', $described['event']);
    }

    /**
     * A withdrawn invitation says whose it was by what the inviter typed, the name the Users list showed for it:
     * never the account's own name, which the company never saw.
     */
    public function test_a_withdrawn_invitation_is_named_as_the_inviter_typed_it()
    {
        User::factory()->withoutCompany()->create(['name' => 'Account Own Name', 'email' => 'ville@example.com']);
        $membership = app(InviteMember::class)->handle($this->company, 'Ville Typed', 'ville@example.com', Role::Viewer, $this->admin);

        $this->actingAs($this->admin)->post(route('admin.users.deactivate', $membership))->assertSessionHasNoErrors();

        $described = app(AuditTrail::class)->describe(AuditEntry::query()->where('subject_type', 'core.membership')->where('subject_id', $membership->id)->orderBy('id')->get());
        $this->assertSame(['Invited', 'Invitation withdrawn'], array_column($described, 'event'));
        $this->assertSame(['type' => 'user', 'name' => 'Ada Admin'], $described[1]['actor']);
        $this->assertSame(['Ville Typed', 'Ville Typed'], array_column(array_column($described, 'subject'), 'name'));
        $this->assertNoEntryContains('Ville', 'ville@example.com');
    }

    public function test_an_invitation_the_platform_withdrew_is_named_as_it_was_typed()
    {
        $platformAdmin = $this->platformAdmin();
        $acme = app(CreateCompany::class)->handle('Acme', 'acme', 'Anna Mistyped', 'ana@exmaple.com')->company;
        $mistyped = $acme->pendingAdminInvitation()->sole();

        $this->actingAs($platformAdmin)
            ->post(route('platform.companies.first-admin', $acme), ['admin_name' => 'Anna Admin', 'admin_email' => 'anna@example.com'])
            ->assertSessionHasNoErrors();

        $this->enterCompany($acme);
        $withdrawn = AuditEntry::query()->where('subject_id', $mistyped->id)->where('event', 'invitation_withdrawn')->sole();
        $this->assertSame('Anna Mistyped', $this->describe($withdrawn)['subject']['name']);
        $this->assertSame(['type' => 'platform', 'name' => null], $this->describe($withdrawn)['actor']);
        $this->assertSame('Invitation withdrawn', $this->describe($withdrawn)['event']);
    }

    public function test_a_declined_invitation_of_a_demo_company_is_nameless_too()
    {
        // A demo company keeps the declined row (its made-up data may name the person), withdrawn instead of deleted.
        $this->company->forceFill(['is_demo' => true])->save();
        $person = User::factory()->withoutCompany()->create(['name' => 'Account Own Name']);
        $invitation = Membership::factory()->invited()->create([
            'company_id' => $this->company->id, 'user_id' => $person->id, 'known_name' => 'Typed Name',
        ]);

        $this->actingAs($person)->post(route('invitations.decline', ['invitation' => $invitation->id]))->assertRedirect();
        $this->enterCompany($this->company);

        $this->assertNull($this->describe(AuditEntry::query()->where('event', 'declined')->sole())['subject']['name']);

        // Invited again and then withdrawn by an admin, it is an ordinary withdrawn invitation, named as typed.
        app(InviteMember::class)->handle($this->company, 'Typed Again', $person->email, Role::Viewer, $this->admin);
        $this->actingAs($this->admin)->post(route('admin.users.deactivate', $invitation))->assertSessionHasNoErrors();
        $this->assertSame('Typed Again', $this->describe(AuditEntry::query()->where('event', 'declined')->sole())['subject']['name']);
    }

    /**
     * The company's audit log page: a withdrawn invitation reads as that, by the admin who withdrew it, not as a
     * member deactivated; a declined one is the invited person's doing, still without any name of theirs.
     */
    public function test_the_audit_log_page_says_who_withdrew_and_who_declined_an_invitation()
    {
        $person = User::factory()->withoutCompany()->create(['name' => 'Account Own Name']);
        $declined = Membership::factory()->invited()->create([
            'company_id' => $this->company->id, 'user_id' => $person->id, 'known_name' => 'Typed Name',
        ]);
        $withdrawn = app(InviteMember::class)->handle($this->company, 'Wanda Withdrawn', 'wanda@example.com', Role::Viewer, $this->admin);
        $this->actingAs($this->admin)->post(route('admin.users.deactivate', $withdrawn))->assertSessionHasNoErrors();
        $this->actingAs($person)->post(route('invitations.decline', ['invitation' => $declined->id]))->assertRedirect();
        $this->enterCompany($this->company);

        $this->actingAs($this->admin)->get(route('admin.audit-log'))
            ->assertDontSee('Account Own Name')
            ->assertDontSee('Typed Name')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.data.0.event', 'Invitation declined')
                ->where('entries.data.0.actor', ['type' => 'invited_person', 'name' => null])
                ->where('entries.data.0.subject.name', null)
                ->where('entries.data.1.event', 'Invitation withdrawn')
                ->where('entries.data.1.actor', ['type' => 'user', 'name' => 'Ada Admin'])
                ->where('entries.data.1.subject.name', 'Wanda Withdrawn'));
    }

    public function test_role_changes_deactivation_and_reactivation_record_their_events_without_the_names_kept()
    {
        $member = User::factory()->buyer()->create(['name' => 'Bea Buyer', 'email' => 'bea@example.com']);
        $membership = $member->memberships()->sole();
        $this->actingAs($this->admin);

        $this->patch(route('admin.users.update', $membership), ['role' => 'viewer'])->assertSessionHasNoErrors();
        $this->post(route('admin.users.deactivate', $membership))->assertSessionHasNoErrors();
        $this->post(route('admin.users.reactivate', $membership))->assertSessionHasNoErrors();

        $events = $this->eventsOf('core.membership');
        $this->assertSame(['updated', ['role' => ['buyer', 'viewer']]], $events[0]);
        $this->assertSame(['deactivated', 'reactivated'], [$events[1][0], $events[2][0]]);
        $this->assertSame(['deactivated_at'], array_keys($events[1][1]));
        $this->assertSame([null], array_column($events[2][1], 1));
        // known_name and known_email were filled on deactivation; they are copies, never recorded.
        $this->assertNoEntryContains('Bea', 'bea@example.com');
        $this->assertSame(1, AuditEntry::query()->where('actor_user_id', $this->admin->id)->where('event', 'deactivated')->count());
    }

    public function test_the_platform_creating_a_company_reads_as_platform_in_the_new_companys_log()
    {
        $platformAdmin = $this->platformAdmin();

        $this->actingAs($platformAdmin)->post(route('platform.companies.store'), [
            'name' => 'Nova Oy', 'slug' => 'nova', 'admin_name' => 'Nora Admin', 'admin_email' => 'nora@example.com',
        ])->assertSessionHasNoErrors();

        $this->enterCompany(Company::query()->where('slug', 'nova')->sole());
        $this->assertSame([
            ['core.company', 'created', 'platform', $platformAdmin->id, ['name' => [null, 'Nova Oy'], 'slug' => [null, 'nova']]],
            ['core.membership', 'invited', 'platform', $platformAdmin->id, ['role' => [null, 'admin']]],
        ], AuditEntry::query()->where('subject_type', 'like', 'core.%')->orderBy('id')->get()->map(fn (AuditEntry $entry) => [
            $entry->subject_type, $entry->event, $entry->actor_type, $entry->actor_user_id, $entry->changes,
        ])->all());
        foreach (AuditEntry::query()->where('actor_type', '!=', 'system')->get() as $entry) {
            $this->assertSame(['type' => 'platform', 'name' => null], $this->describe($entry)['actor']);
        }
        $this->assertNoEntryContains($platformAdmin->name, $platformAdmin->email);
    }

    public function test_the_platform_renaming_suspending_and_reopening_a_company_is_recorded_in_it()
    {
        $platformAdmin = $this->platformAdmin();
        $this->company->update(['name' => 'Acme']);
        $this->actingAs($platformAdmin);

        $this->put(route('platform.companies.update', $this->company), ['name' => 'Acme Group', 'slug' => 'acme-group'])->assertSessionHasNoErrors();
        $this->post(route('platform.companies.suspend', $this->company))->assertSessionHasNoErrors();
        $this->post(route('platform.companies.reopen', $this->company))->assertSessionHasNoErrors();
        // Platform pages open no company; the test opens it again to read its log.
        $this->enterCompany($this->company);

        $entries = AuditEntry::query()->where('actor_type', 'platform')->orderBy('id')->get();
        $this->assertSame(['updated', 'suspended', 'reopened'], $entries->pluck('event')->all());
        $this->assertSame(['name' => ['Acme', 'Acme Group'], 'slug' => [$this->company->getOriginal('slug'), 'acme-group']], $entries[0]->changes);
        $this->assertSame(['Updated', 'Suspended', 'Reopened'], array_column(app(AuditTrail::class)->describe($entries), 'event'));
    }

    public function test_the_platform_making_a_member_admin_records_the_role_and_the_withdrawn_admin_invitations()
    {
        $platformAdmin = $this->platformAdmin();
        $member = User::factory()->buyer()->create();
        $waiting = Membership::factory()->invited()->create(['company_id' => $this->company->id, 'role' => Role::Admin]);
        $this->admin->memberships()->update(['role' => Role::Buyer]);

        $this->actingAs($platformAdmin)
            ->post(route('platform.companies.promote-member', $this->company), ['membership_id' => $member->memberships()->sole()->id])
            ->assertSessionHasNoErrors();
        $this->enterCompany($this->company);

        $promoted = AuditEntry::query()->where('subject_type', 'core.membership')->where('subject_id', $member->memberships()->sole()->id)->sole();
        $this->assertSame(['updated', 'platform', ['role' => ['buyer', 'admin']]], [$promoted->event, $promoted->actor_type, $promoted->changes]);
        // Withdrawn with one update that no model event sees: recorded by WithdrawAdminInvitations.
        $withdrawn = AuditEntry::query()->where('subject_type', 'core.membership')->where('subject_id', $waiting->id)->where('actor_type', 'platform')->sole();
        $this->assertSame('invitation_withdrawn', $withdrawn->event);
        $this->assertNotNull($withdrawn->changes['deactivated_at'][1] ?? null);
    }

    public function test_the_platform_inviting_a_corrected_first_admin_records_the_withdrawn_invitation()
    {
        $platformAdmin = $this->platformAdmin();
        $acme = app(CreateCompany::class)->handle('Acme', 'acme', 'Anna Admin', 'ana@exmaple.com')->company;
        $mistyped = $acme->pendingAdminInvitation()->sole();

        $this->actingAs($platformAdmin)
            ->post(route('platform.companies.first-admin', $acme), ['admin_name' => 'Anna Admin', 'admin_email' => 'anna@example.com'])
            ->assertSessionHasNoErrors();

        $this->enterCompany($acme);
        $entries = AuditEntry::query()->where('actor_type', 'platform')->where('subject_type', 'core.membership')->orderBy('id')->get();
        $corrected = $acme->pendingAdminInvitation()->sole();
        $this->assertSame([[$corrected->id, 'invited'], [$mistyped->id, 'invitation_withdrawn']],
            $entries->map(fn (AuditEntry $entry) => [$entry->subject_id, $entry->event])->all());
    }

    public function test_api_clients_record_name_scopes_and_responsible_person_but_never_the_secret()
    {
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->post(route('admin.api-clients.store'), ['name' => 'ERP', 'scopes' => ['suppliers:read'], 'responsible_user_id' => $this->admin->id])
            ->assertSessionHasNoErrors();
        $client = ApiClient::query()->sole();
        $buyer = User::factory()->buyer()->create();
        $this->put(route('admin.api-clients.update', $client), ['name' => 'ERP 2', 'scopes' => ['suppliers:read'], 'responsible_user_id' => $buyer->id])
            ->assertSessionHasNoErrors();
        $this->post(route('admin.api-clients.secret.regenerate', $client))->assertSessionHasNoErrors();
        $secret = app(RegenerateApiClientSecret::class)->handle($client->fresh() ?? $client);
        $this->post(route('admin.api-clients.revoke', $client))->assertSessionHasNoErrors();

        $this->assertSame([
            ['created', ['name' => [null, 'ERP'], 'responsible_user_id' => [null, $this->admin->id], 'scopes' => [null, ['Read suppliers']]]],
            ['updated', ['name' => ['ERP', 'ERP 2'], 'responsible_user_id' => [$this->admin->id, $buyer->id]]],
            ['secret_regenerated', null],
            ['secret_regenerated', null],
            ['revoked', null],
        ], $this->eventsOf('core.api_client'));
        $this->assertSame(['ERP', 'ERP 2', 'ERP 2', 'ERP 2', 'ERP 2'], AuditEntry::query()->orderBy('id')->pluck('subject_label')->all());
        // The client's id is a UUID, which an entry doesn't hold.
        $this->assertSame([null], AuditEntry::query()->distinct()->pluck('subject_id')->all());
        $this->assertNoEntryContains('secret', $secret, (string) $client->fresh()?->secret);
        $this->assertSame(
            ['Created', 'Updated', 'Secret regenerated', 'Secret regenerated', 'Revoked'],
            array_column(app(AuditTrail::class)->describe(AuditEntry::query()->orderBy('id')->get()), 'event'),
        );
    }

    public function test_the_projects_a_client_may_read_join_its_entry_by_code_and_name_for_admins_only()
    {
        $substation = Project::factory()->create(['code' => 'P100', 'name' => 'Substation']);
        $windFarm = Project::factory()->create(['code' => 'P200', 'name' => 'Wind farm']);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);

        $input = ['name' => 'ERP', 'scopes' => ['projects:read'], 'responsible_user_id' => $this->admin->id];
        $this->post(route('admin.api-clients.store'), [...$input, 'records' => ['projects' => [$windFarm->id, $substation->id]]])
            ->assertSessionHasNoErrors();
        $client = ApiClient::query()->sole();
        $this->put(route('admin.api-clients.update', $client), [...$input, 'records' => ['projects' => [$windFarm->id]]])
            ->assertSessionHasNoErrors();
        $this->put(route('admin.api-clients.update', $client), [...$input, 'scopes' => ['suppliers:read']])
            ->assertSessionHasNoErrors();

        $this->assertSame([
            ['created', ['name' => [null, 'ERP'], 'projects' => [null, ['P100 Substation', 'P200 Wind farm']], 'responsible_user_id' => [null, $this->admin->id], 'scopes' => [null, ['Read projects']]]],
            ['updated', ['projects' => [['P100 Substation', 'P200 Wind farm'], ['P200 Wind farm']]]],
            ['updated', ['projects' => [['P200 Wind farm'], null], 'scopes' => [['Read projects'], ['Read suppliers']]]],
        ], $this->eventsOf('core.api_client'));

        $buyer = User::factory()->buyer()->create();
        Project::factory()->withMember($buyer, ProjectRole::ProjectManager)->create();
        $this->assertSame(0, AuditEntry::query()->visibleTo($buyer)->where('subject_type', 'core.api_client')->count());
        $this->assertSame(3, AuditEntry::query()->visibleTo($this->admin)->where('subject_type', 'core.api_client')->count());
    }

    public function test_saving_when_the_client_was_last_used_records_nothing()
    {
        $client = app(CreateApiClient::class)->handle($this->company, 'ERP', [], $this->admin->id);
        $before = AuditEntry::query()->count();

        $client->recordUse();
        $client->forceFill(['last_used_at' => now()->subDay()])->save();

        $this->assertSame($before, AuditEntry::query()->count());
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>|null}>
     */
    private function eventsOf(string $subjectType): array
    {
        return AuditEntry::query()->where('subject_type', $subjectType)->orderBy('id')->get()
            // The database keeps a change's fields in an order of its own.
            ->map(fn (AuditEntry $entry) => [$entry->event, $entry->changes === null ? null : collect($entry->changes)->sortKeys()->all()])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(?AuditEntry $entry): array
    {
        $this->assertNotNull($entry);

        return app(AuditTrail::class)->describe(collect([$entry]))[0];
    }

    private function assertNoEntryContains(?string ...$texts): void
    {
        foreach (array_filter($texts) as $text) {
            $this->assertSame(0, DB::table('audit_entries')
                ->whereRaw("coalesce(changes::text, '') || coalesce(subject_label, '') ilike ?", ['%'.$text.'%'])
                ->count(), "An audit entry contains [{$text}].");
        }
    }

    private function platformAdmin(): User
    {
        $platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->withoutCompany()->create(['name' => 'Pia Platform']);
        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $platformAdmin->id]);

        return $platformAdmin;
    }
}
