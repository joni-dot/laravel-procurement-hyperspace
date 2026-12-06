<?php

namespace Tests\Feature\Audit;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Audit\AuditKinds;
use App\Audit\AuditLog;
use App\Audit\AuditTrail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabase;
use Tests\Feature\Audit\Fixtures\TestAuditKind;
use Tests\TestCase;

/**
 * History reads as words: people as the company knows them, values the way the rest of the app shows them,
 * and only the entries the reader may see.
 */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
        app(AuditKinds::class)->register(new TestAuditKind);
    }

    public function test_each_field_type_reads_as_words()
    {
        $owner = User::factory()->buyer()->create(['name' => 'Olli Owner']);
        $this->actingAs($this->admin);

        app(AuditLog::class)->record(TestAuditKind::things(), 'updated', 3, [
            'title' => ['Old', 'New'],
            'amount' => ['2.000', '12.50'],
            'price' => ['1000.5', 2500],
            'urgent' => [false, true],
            'due_on' => ['2026-12-01', '2026-12-24'],
            'done_at' => [null, '2026-12-06T10:00:00+00:00'],
            'role' => ['viewer', 'buyer'],
            'owner_id' => [null, $owner->id],
            'parent_id' => [1, 2],
            'tags' => [['A'], ['A', 'B']],
            'note' => ['secret', 'more secret'],
        ], label: 'Thing three');

        $entry = $this->describeAll()[0];

        $this->assertSame(['type' => 'user', 'name' => 'Ada Admin'], $entry['actor']);
        $this->assertSame('Updated', $entry['event']);
        $this->assertSame(['type' => 'Thing', 'name' => 'Thing three', 'url' => '/things/3'], $entry['subject']);
        $this->assertSame([
            ['field' => 'Title', 'type' => 'text', 'old' => 'Old', 'new' => 'New'],
            ['field' => 'Amount', 'type' => 'text', 'old' => '2', 'new' => '12.5'],
            ['field' => 'Price', 'type' => 'text', 'old' => '1000.50', 'new' => '2500.00'],
            ['field' => 'Urgent', 'type' => 'text', 'old' => 'No', 'new' => 'Yes'],
            ['field' => 'Due', 'type' => 'date', 'old' => '2026-12-01', 'new' => '2026-12-24'],
            ['field' => 'Done', 'type' => 'datetime', 'old' => null, 'new' => '2026-12-06T10:00:00+00:00'],
            ['field' => 'Role', 'type' => 'text', 'old' => 'Viewer', 'new' => 'Buyer'],
            ['field' => 'Owner', 'type' => 'text', 'old' => null, 'new' => 'Olli Owner'],
            ['field' => 'Parent', 'type' => 'text', 'old' => 'Parent one', 'new' => 'Deleted'],
            ['field' => 'Tags', 'type' => 'text', 'old' => 'A', 'new' => 'A, B'],
            ['field' => 'Note', 'type' => 'private', 'old' => null, 'new' => null],
        ], $entry['changes']);
    }

    public function test_a_former_member_keeps_the_name_the_company_knew()
    {
        $leaver = User::factory()->buyer()->create(['name' => 'Lea Leaver']);
        $this->actingAs($leaver);
        app(AuditLog::class)->record(TestAuditKind::things(), 'created', 1);
        DB::table('memberships')->where('company_id', $this->company->id)->where('user_id', $leaver->id)->update(['deactivated_at' => now(), 'known_name' => 'Lea Leaver']);
        $leaver->forceFill(['name' => 'Lea Newname'])->save();

        $this->assertSame('Lea Leaver', $this->describeAll()[0]['actor']['name']);
    }

    public function test_the_platform_and_the_system_are_never_named()
    {
        $platformAdmin = User::factory()->platformAdmin()->create(['name' => 'Pat Platform']);
        app(AuditLog::class)->actingAs(AuditActor::platform($platformAdmin), fn () => app(AuditLog::class)->record(TestAuditKind::things(), 'created', 1));
        app(AuditLog::class)->record(TestAuditKind::things(), 'created', 2);

        $this->assertSame(
            [['type' => 'system', 'name' => null], ['type' => 'platform', 'name' => null]],
            array_column($this->describeAll(), 'actor'),
        );
    }

    public function test_records_whose_names_are_not_kept_are_named_as_they_are_now()
    {
        app(AuditLog::class)->record(TestAuditKind::people(), 'updated', 1, ['email' => null]);
        app(AuditLog::class)->record(TestAuditKind::people(), 'deleted', 99);

        $this->assertSame([null, 'Person one'], array_map(fn (array $entry) => $entry['subject']['name'], $this->describeAll()));
    }

    public function test_only_entries_of_registered_kinds_that_the_reader_may_see_show()
    {
        $viewer = User::factory()->create();
        app(AuditLog::class)->record(TestAuditKind::things(), 'created', 1);
        app(AuditLog::class)->record(TestAuditKind::people(), 'created', 1);
        DB::table('audit_entries')->insert(['actor_type' => 'system', 'subject_type' => 'gone.module', 'event' => 'created', 'created_at' => now()]);

        // Nothing is hidden from the admin, so the query has no condition at all; the gone module's entry is left
        // out when the entries are described.
        $this->assertSame(['Person', 'Thing'], collect($this->describeAll())->pluck('subject.type')->sort()->values()->all());
        $this->assertSame(['test.thing'], AuditEntry::query()->visibleTo($viewer)->pluck('subject_type')->all());
    }

    public function test_a_reader_nothing_is_hidden_from_gets_no_condition_on_kinds()
    {
        $viewer = User::factory()->create();

        $this->assertSame([], AuditEntry::query()->visibleTo($this->admin)->getQuery()->wheres);
        $this->assertNotSame([], AuditEntry::query()->visibleTo($viewer)->getQuery()->wheres);
    }

    public function test_a_page_is_never_counted()
    {
        app(AuditLog::class)->record(TestAuditKind::things(), 'created', 1);
        DB::enableQueryLog();

        app(AuditTrail::class)->page(AuditEntry::query()->visibleTo($this->admin), request());

        $this->assertSame([], array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'count('))));
    }

    public function test_a_page_of_history_takes_the_same_queries_however_many_entries()
    {
        $people = User::factory()->buyer()->count(5)->create();
        $record = function (int $times) use ($people): void {
            foreach (range(1, $times) as $i) {
                $this->actingAs($people[$i % 5]);
                app(AuditLog::class)->record(TestAuditKind::things(), 'updated', $i, ['owner_id' => [$people[0]->id, $people[$i % 5]->id], 'parent_id' => [1, $i]]);
                app(AuditLog::class)->record(TestAuditKind::people(), 'updated', $i, ['email' => null]);
            }
        };

        $record(2);
        // The reader's role is looked up once per request.
        $this->admin->isAdmin();
        $few = $this->countQueries(fn () => app(AuditTrail::class)->page(AuditEntry::query()->visibleTo($this->admin), request()));
        $record(20);
        $many = $this->countQueries(fn () => app(AuditTrail::class)->page(AuditEntry::query()->visibleTo($this->admin), request()));

        $this->assertSame($few, $many);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function describeAll(): array
    {
        return app(AuditTrail::class)->describe(AuditEntry::query()->visibleTo($this->admin)->orderByDesc('id')->get());
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
