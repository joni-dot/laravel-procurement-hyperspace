<?php

namespace Tests\Feature\Admin;

use App\Audit\AuditActor;
use App\Audit\AuditKinds;
use App\Audit\AuditLog;
use App\Auth\StrongSignIn;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\Feature\Audit\Fixtures\TestAuditKind;
use Tests\TestCase;

/**
 * Administration → Audit log: the company's whole log for its admins only, newest first, paged with a cursor
 * (it is never counted) and filtered by person, kind of record and date (README "Audit log").
 */
class AuditLogPageTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
        app(AuditKinds::class)->register(new TestAuditKind);
    }

    public function test_only_the_companys_admins_open_it()
    {
        $this->get(route('admin.audit-log'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->buyer()->create())->get(route('admin.audit-log'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('admin.audit-log'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.audit-log'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/audit-log/Index')->where('auth.can.viewAuditLog', true));
    }

    public function test_a_platform_admin_who_is_not_a_member_gets_nothing()
    {
        $platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->withoutCompany()->create();
        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $platformAdmin->id]);

        $this->actingAs($platformAdmin)->get(route('admin.audit-log'))->assertNotFound();
    }

    public function test_the_menu_offers_it_to_admins_only()
    {
        $this->actingAs(User::factory()->buyer()->create())->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.can.viewAuditLog', false));
    }

    public function test_no_platform_page_reads_the_log()
    {
        $this->record('Secret thing');
        $platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->withoutCompany()->create();
        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $platformAdmin->id]);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->actingAs($platformAdmin)->get(route('platform.companies.index'))->assertOk()->assertDontSee('Secret thing');

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'audit_entries'))));
    }

    public function test_it_lists_the_companys_entries_newest_first_as_words()
    {
        $this->record('First');
        $this->record('Second');
        $other = Company::factory()->create();
        $this->enterCompany($other);
        $this->record('Another company');
        $this->enterCompany(Company::query()->whereKeyNot($other->id)->orderBy('id')->firstOrFail());

        $this->openLog()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('entries.data', 2)
                ->where('entries.data.0.subject.name', 'Second')
                ->where('entries.data.0.actor', ['type' => 'user', 'name' => 'Ada Admin'])
                ->where('entries.data.1.subject.name', 'First')
                ->where('entries.next_page_url', null)
                ->where('entries.prev_page_url', null)
                ->missing('entries.total'));
    }

    public function test_a_change_made_through_the_api_names_the_api_client_and_belongs_to_no_person()
    {
        $client = $this->apiClientNamed('ERP integration');
        app(AuditLog::class)->actingAs(AuditActor::apiClient($client), fn () => $this->record('By the ERP'));

        $this->openLog()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.data.0.subject.name', 'By the ERP')
                ->where('entries.data.0.actor', ['type' => 'api_client', 'name' => 'ERP integration']));

        $this->openLog(['person' => $this->admin->id])
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 0));
    }

    public function test_it_pages_with_a_cursor_fifty_at_a_time()
    {
        foreach (range(1, 55) as $number) {
            $this->record("Thing {$number}");
        }

        $first = $this->openLog()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('entries.data', 50)
            ->where('entries.data.0.subject.name', 'Thing 55')
            ->where('entries.prev_page_url', null));
        $older = $first->viewData('page')['props']['entries']['next_page_url'];

        $this->get($older)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('entries.data', 5)
            ->where('entries.data.0.subject.name', 'Thing 5')
            ->where('entries.next_page_url', null)
            ->whereNot('entries.prev_page_url', null));
    }

    public function test_a_broken_cursor_starts_from_the_newest_entry()
    {
        $this->record('Newest');
        $forged = base64_encode((string) json_encode(['audit_entries.id' => "1' or '1", '_pointsToNextItems' => true]));

        foreach ([$forged, 'not-a-cursor', base64_encode('{"id": 1}')] as $cursor) {
            $this->openLog(['cursor' => $cursor])->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('entries.data.0.subject.name', 'Newest'));
        }
    }

    public function test_it_filters_by_person_and_never_shows_the_platforms_entries_as_theirs()
    {
        $buyer = User::factory()->buyer()->create(['name' => 'Bea Buyer']);
        $this->record('By Ada');
        $this->record('By Bea', $buyer);
        // A platform admin who is also a member: what they did as the platform is not theirs.
        app(AuditLog::class)->actingAs(AuditActor::platform($buyer), fn () => $this->record('By the platform', $buyer));

        $this->openLog(['person' => $buyer->id])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.person', $buyer->id)
                ->has('entries.data', 1)
                ->where('entries.data.0.subject.name', 'By Bea'));
    }

    public function test_it_filters_by_kind_of_record()
    {
        $this->record('A thing');
        app(AuditLog::class)->record(TestAuditKind::people(), 'updated', 1, ['email' => null]);

        $this->openLog(['type' => 'test.person'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.type', 'test.person')
                ->has('entries.data', 1)
                ->where('entries.data.0.subject.type', 'Person')
                ->where('types', fn ($types) => collect($types)->contains(fn ($type) => $type['value'] === 'core.membership' && $type['label'] === 'Member')));
    }

    /**
     * Supplier categories and a project's package categories are different records; two kinds read alike would
     * leave the admin guessing which one a filter choice means.
     */
    public function test_every_kind_of_record_has_its_own_name()
    {
        $this->openLog()->assertInertia(fn (AssertableInertia $page) => $page->where('types', function ($types) {
            $labels = collect($types)->pluck('label');
            $this->assertSame([], $labels->duplicates()->values()->all());
            $this->assertContains('Supplier category', $labels);
            $this->assertContains('Package category', $labels);

            return true;
        }));
    }

    public function test_it_filters_by_days_in_the_readers_time_zone()
    {
        $this->travelTo('2026-12-01 12:00:00');
        $this->record('December first');
        $this->travelTo('2026-12-02 23:30:00');
        $this->record('Late on the second in UTC, the third in Helsinki');
        $this->travelTo('2026-12-03 12:00:00');
        $this->record('December third');

        $names = fn (array $filters) => array_column(array_column($this->openLog($filters)->viewData('page')['props']['entries']['data'], 'subject'), 'name');

        $this->assertSame(['Late on the second in UTC, the third in Helsinki'], $names(['from' => '2026-12-02', 'to' => '2026-12-02']));
        $this->assertSame(['December third', 'Late on the second in UTC, the third in Helsinki'], $names(['from' => '2026-12-03', 'tz' => 'Europe/Helsinki']));
        $this->assertSame(['December first'], $names(['to' => '2026-12-01']));
    }

    public function test_a_day_with_a_clock_change_ends_at_the_readers_next_midnight()
    {
        // Helsinki's clocks go back on 2026-10-25, so that day is 25 hours long and ends at 22:00 UTC.
        $this->travelTo('2026-10-25 21:30:00');
        $this->record('Half past eleven in Helsinki');
        $this->travelTo('2026-10-25 22:30:00');
        $this->record('Half past midnight in Helsinki');

        $names = array_column(array_column($this->openLog(['from' => '2026-10-25', 'to' => '2026-10-25', 'tz' => 'Europe/Helsinki'])->viewData('page')['props']['entries']['data'], 'subject'), 'name');

        $this->assertSame(['Half past eleven in Helsinki'], $names);
    }

    public function test_the_newest_page_has_no_condition_on_kinds_so_it_reads_the_newest_entries_by_index()
    {
        $this->record('Something');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->openLog()->assertOk();

        $logQueries = array_values(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from "audit_entries"')));
        $this->assertCount(1, $logQueries);
        $this->assertStringNotContainsString('subject_type', $logQueries[0]);
    }

    public function test_entries_of_a_module_that_is_gone_never_show()
    {
        $this->record('Still here');
        DB::table('audit_entries')->insert(['actor_type' => 'system', 'subject_type' => 'gone.module', 'subject_label' => 'Gone', 'event' => 'created', 'created_at' => now()]);

        $names = array_column(array_column($this->openLog()->viewData('page')['props']['entries']['data'], 'subject'), 'name');

        $this->assertSame(['Still here'], $names);
    }

    public function test_filter_values_that_are_not_allowed_count_as_no_filter()
    {
        $this->record('Kept');
        $stranger = User::factory()->withoutCompany()->create();

        foreach ([
            ['type' => "test.thing' or 1=1 --"],
            ['type' => ['test.thing']],
            ['person' => $stranger->id],
            ['person' => 'abc'],
            ['from' => '2026-13-45'],
            ['to' => 'yesterday'],
            ['from' => '2026-12-01', 'tz' => 'Mars/Olympus'],
        ] as $filters) {
            $this->openLog($filters)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.data.0.subject.name', 'Kept'));
        }

        $this->openLog(['type' => 'srm.unknown', 'person' => $stranger->id, 'from' => 'x'])
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filters', ['person' => null, 'type' => null, 'from' => null, 'to' => null]));
    }

    public function test_the_people_to_choose_from_are_those_who_joined_named_as_the_company_knows_them()
    {
        $former = User::factory()->buyer()->create(['name' => 'Later Name']);
        $former->memberships()->update(['deactivated_at' => now(), 'known_name' => 'Former Member']);
        User::factory()->invited()->create(['name' => 'Never Joined']);

        $this->openLog()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('people', [
                ['id' => $this->admin->id, 'name' => 'Ada Admin'],
                ['id' => $former->id, 'name' => 'Former Member'],
            ]));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_entries()
    {
        $buyer = User::factory()->buyer()->create();
        $client = $this->apiClientNamed('ERP integration');
        $this->record('One');
        $this->record('Two', $buyer);
        app(AuditLog::class)->actingAs(AuditActor::apiClient($client), fn () => $this->record('Three'));
        // The first visit also records the company as the last one opened.
        $this->openLog();
        $few = $this->countQueries();

        foreach (range(1, 60) as $number) {
            $this->record("Thing {$number}", $number % 2 === 0 ? $buyer : $this->admin);
            app(AuditLog::class)->actingAs(AuditActor::apiClient($client), fn () => $this->record("API thing {$number}"));
        }

        $this->assertSame($few, $this->countQueries());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function openLog(array $filters = []): TestResponse
    {
        // A fresh copy each time, so no request finds the person's role already looked up by an earlier one.
        return $this->actingAs($this->admin->fresh() ?? $this->admin)->get(route('admin.audit-log', $filters))->assertOk();
    }

    private function record(string $title, ?User $by = null): void
    {
        $this->actingAs($by ?? $this->admin);
        app(AuditLog::class)->record(TestAuditKind::things(), 'updated', 1, ['title' => ['Old', $title]], label: $title);
    }

    private function apiClientNamed(string $name): ApiClient
    {
        return app(AuditLog::class)->withoutRecording(function () use ($name) {
            $client = $this->createApiClient();
            $client->forceFill(['name' => $name])->save();

            return $client;
        });
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->openLog();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
