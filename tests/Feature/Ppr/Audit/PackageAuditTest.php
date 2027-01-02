<?php

namespace Tests\Feature\Ppr\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * A package's changes are recorded with the person who made them (README "Audit log"): its details, dates and
 * risk flag, never the text of its description, notes or flag reason.
 */
class PackageAuditTest extends TestCase
{
    use RefreshDatabase, SendsFormVersions;

    private User $manager;

    private Project $project;

    private ProjectCategory $electrical;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->project = Project::factory()->withDefaultMilestones()->withMember($this->manager, ProjectRole::ProjectManager)->create(['code' => 'P100']);
        $this->electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE', 'name' => 'Electrical']);
    }

    public function test_adding_a_package_records_its_number_title_category_and_place_in_the_tree()
    {
        $parent = $this->addPackage('Transformer');
        $child = $this->addPackage('Core', $parent);

        $entry = $this->latestEntryOf($child);
        $this->assertSame('created', $entry->event);
        $this->assertSame('user', $entry->actor_type);
        $this->assertSame($this->manager->id, $entry->actor_user_id);
        $this->assertSame('P100-ELE-0001.01 Core', $entry->subject_label);
        $this->assertSame($this->project->id, $entry->getAttribute('project_id'));
        $this->assertSame($child->id, $entry->getAttribute('package_id'));
        $this->assertEquals([
            'number' => [null, 'P100-ELE-0001.01'],
            'title' => [null, 'Core'],
            'parent_id' => [null, $parent->id],
            'category_id' => [null, $this->electrical->id],
            'status' => [null, 'draft'],
        ], $entry->changes);
    }

    public function test_saving_a_package_records_the_changed_fields_and_keeps_free_text_private()
    {
        $package = $this->addPackage('Transformer');
        $owner = $this->member(ProjectRole::PackageOwner);

        $this->actingAs($this->manager)->put(route('projects.packages.update', [$this->project, $package]), [...$this->packageFormVersion($package),
            'title' => 'Main transformer',
            'category_id' => $this->electrical->id,
            'status' => 'tendering',
            'purchase_type' => 'equipment',
            'quantity' => 2,
            'unit' => 'pcs',
            'owner_id' => $owner->id,
            'buyer_id' => null,
            'description' => 'Secret description',
            'notes' => 'Secret notes',
        ])->assertSessionHasNoErrors();

        $entry = $this->latestEntryOf($package);
        $this->assertSame('updated', $entry->event);
        $this->assertSame('P100-ELE-0001 Main transformer', $entry->subject_label);
        $this->assertEquals([
            'title' => ['Transformer', 'Main transformer'],
            'status' => ['draft', 'tendering'],
            'purchase_type' => [null, 'equipment'],
            'quantity' => [null, '2.000'],
            'unit' => [null, 'pcs'],
            'owner_id' => [null, $owner->id],
            'description' => null,
            'notes' => null,
        ], $entry->changes);
        $this->assertSame(0, AuditEntry::query()->whereRaw("changes::text like '%Secret%'")->count());
    }

    public function test_the_risk_level_people_were_told_about_and_the_tree_bookkeeping_are_not_recorded()
    {
        $package = $this->addPackage('Transformer');
        $before = AuditEntry::query()->count();

        $package->forceFill(['notified_risk_level' => 'red', 'last_sub_number' => 5])->save();

        $this->assertSame($before, AuditEntry::query()->count());
    }

    public function test_flagging_and_clearing_the_risk_flag_are_events_of_their_own_without_the_reason()
    {
        $package = $this->addPackage('Transformer');
        $flag = route('projects.packages.risk-flag.store', [$this->project, $package]);

        $this->actingAs($this->manager)->post($flag, ['reason' => 'Supplier in secret trouble'])->assertSessionHasNoErrors();
        $this->assertSame('risk_flagged', $this->latestEntryOf($package)->event);
        $this->assertEquals(['risk_flag_reason' => null], $this->latestEntryOf($package)->changes);

        $this->actingAs($this->manager)->delete($flag)->assertSessionHasNoErrors();
        $this->assertSame('risk_flag_cleared', $this->latestEntryOf($package)->event);

        $this->assertSame(0, AuditEntry::query()->whereRaw("changes::text like '%secret%'")->count());
    }

    public function test_flagging_again_with_the_same_reason_is_recorded_as_whoever_took_the_flag_over()
    {
        $package = $this->addPackage('Transformer');
        $flag = route('projects.packages.risk-flag.store', [$this->project, $package]);
        $other = User::factory()->create();
        $this->project->members()->forceCreate(['user_id' => $other->id, 'role' => ProjectRole::ProjectManager]);

        $this->actingAs($this->manager)->post($flag, ['reason' => 'Late steel'])->assertSessionHasNoErrors();
        $this->travel(2)->hours();
        $this->actingAs($other)->post($flag, ['reason' => 'Late steel'])->assertSessionHasNoErrors();

        $entry = $this->latestEntryOf($package);
        $this->assertSame(['risk_flagged', $other->id, null], [$entry->event, $entry->actor_user_id, $entry->changes]);
    }

    public function test_saving_dates_records_each_milestones_dates_by_its_name_and_clearing_them_records_what_was_cleared()
    {
        $package = $this->addPackage('Transformer');
        $url = route('projects.packages.schedule.update', [$this->project, $package]);

        $this->actingAs($this->manager)->put($url, [...$this->packageDatesFormVersion($package), 'milestones' => [
            $this->row('Order placed', planned: '2027-01-05', forecast: '2027-01-10', lead: 14),
        ]])->assertSessionHasNoErrors();

        $milestone = PackageMilestone::query()->sole();
        $created = $this->latestEntryOf($package);
        $this->assertSame(['ppr.package_milestone', 'created', 'Order placed'], [$created->subject_type, $created->event, $created->subject_label]);
        $this->assertSame($milestone->id, $created->subject_id);
        $this->assertSame($this->project->id, $created->getAttribute('project_id'));
        $this->assertEquals([
            'planned_date' => [null, '2027-01-05'],
            'forecast_date' => [null, '2027-01-10'],
            'lead_days' => [null, 14],
        ], $created->changes);

        $this->actingAs($this->manager)->put($url, [...$this->packageDatesFormVersion($package), 'milestones' => [$this->row('Order placed')]])->assertSessionHasNoErrors();

        $this->assertSame(0, PackageMilestone::query()->count());
        $cleared = $this->latestEntryOf($package);
        $this->assertSame(['updated', $milestone->id, 'Order placed'], [$cleared->event, $cleared->subject_id, $cleared->subject_label]);
        $this->assertEquals([
            'planned_date' => ['2027-01-05', null],
            'forecast_date' => ['2027-01-10', null],
            'lead_days' => [14, null],
        ], $cleared->changes);
    }

    public function test_saving_dates_adds_only_one_audit_insert_per_milestone_saved()
    {
        $first = $this->addPackage('Transformer');
        $second = $this->addPackage('Switchgear');
        // Saving dates also marks the package as changed, which takes a query only when the clock has moved on since
        // it was last saved. A fixed later moment makes both saves do the same.
        $this->travel(1)->minutes();
        $rows = array_map(fn (string $name) => $this->row($name, forecast: '2027-02-10'), ['Offers received', 'Order placed', 'Delivered from supplier']);
        $save = fn (Package $package) => $this->actingAs($this->manager)->put(route('projects.packages.schedule.update', [$this->project, $package]), [...$this->packageDatesFormVersion($package), 'milestones' => $rows]);

        $withoutLog = $this->countQueries(fn () => app(AuditLog::class)->withoutRecording(fn () => $save($first)));
        $withLog = $this->countQueries(fn () => $save($second));

        $this->assertSame($withoutLog + 3, $withLog);
    }

    public function test_saving_a_package_adds_only_the_audit_insert()
    {
        $package = $this->addPackage('Transformer');
        $url = route('projects.packages.update', [$this->project, $package]);
        $save = fn (string $title) => $this->actingAs($this->manager)->put($url, [...$this->packageFormVersion($package), 'title' => $title, 'category_id' => $this->electrical->id, 'status' => 'draft']);

        $withoutLog = $this->countQueries(fn () => app(AuditLog::class)->withoutRecording(fn () => $save('Main transformer')));
        $withLog = $this->countQueries(fn () => $save('Spare transformer'));

        $this->assertSame($withoutLog + 1, $withLog);
    }

    public function test_quick_add_adds_only_the_audit_insert()
    {
        $add = fn (string $title) => $this->actingAs($this->manager)->post(route('projects.packages.store', $this->project), ['title' => $title, 'category_id' => $this->electrical->id]);
        $add('First');

        $withoutLog = $this->countQueries(fn () => app(AuditLog::class)->withoutRecording(fn () => $add('Second')));
        $withLog = $this->countQueries(fn () => $add('Third'));

        $this->assertSame($withoutLog + 1, $withLog);
    }

    private function addPackage(string $title, ?Package $parent = null): Package
    {
        $this->actingAs($this->manager)
            ->post(route('projects.packages.store', $this->project), ['title' => $title, 'category_id' => $this->electrical->id, 'parent_id' => $parent?->id])
            ->assertSessionHasNoErrors();

        return Package::query()->where('title', $title)->sole();
    }

    private function latestEntryOf(Package $package): AuditEntry
    {
        return AuditEntry::query()->where('package_id', $package->id)->orderByDesc('id')->firstOrFail();
    }

    private function member(ProjectRole $role): User
    {
        $user = User::factory()->create();
        $membership = $this->project->members()->make(['role' => $role]);
        $membership->user_id = $user->id;
        $membership->save();

        return $user;
    }

    /**
     * @return array{id: int, planned_date: string|null, forecast_date: string|null, actual_date: string|null, lead_days: int|null}
     */
    private function row(string $milestone, ?string $planned = null, ?string $forecast = null, ?string $actual = null, ?int $lead = null): array
    {
        return [
            'id' => $this->project->milestones()->where('name', $milestone)->value('id'),
            'planned_date' => $planned,
            'forecast_date' => $forecast,
            'actual_date' => $actual,
            'lead_days' => $lead,
        ];
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
