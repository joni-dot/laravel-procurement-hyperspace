<?php

namespace Tests\Feature\Ppr\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMember;
use App\Modules\Ppr\Models\ProjectMilestone;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A project's own changes are recorded (README "Audit log"): its details and numbering, categories, milestones
 * and members, including the changes made without a model save (moving milestones, taking a person off packages).
 */
class ProjectAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->manager = User::factory()->create(['name' => 'Maria Manager']);
        $this->project = Project::factory()->withDefaultMilestones()->withMember($this->manager, ProjectRole::ProjectManager)->create(['code' => 'P100']);
    }

    public function test_creating_a_project_records_it_its_manager_and_its_milestones_without_the_description()
    {
        $this->actingAs($this->admin)
            ->post(route('projects.store'), ['name' => 'Harbour crane', 'code' => 'H200', 'description' => 'Secret plans', 'manager_id' => $this->manager->id])
            ->assertSessionHasNoErrors();

        $project = Project::query()->where('code', 'H200')->sole();
        $entries = AuditEntry::query()->where('project_id', $project->id)->orderBy('id')->get();

        $this->assertSame(['ppr.project', 'ppr.project_member', ...array_fill(0, 7, 'ppr.project_milestone')], $entries->pluck('subject_type')->all());
        $this->assertSame(['created'], $entries->pluck('event')->unique()->values()->all());
        $this->assertSame('Harbour crane', $entries[0]->subject_label);
        $this->assertNull($entries[0]->changes['description']);
        $this->assertSame([null, 'H200'], $entries[0]->changes['code']);
        $this->assertEquals(['user_id' => [null, $this->manager->id], 'role' => [null, 'project_manager']], $entries[1]->changes);
        $this->assertNull($entries[1]->subject_label, 'A person\'s name is never kept with the entry.');
        $this->assertSame(0, AuditEntry::query()->whereRaw("changes::text like '%Secret%'")->count());
    }

    public function test_numbering_and_risk_warnings_are_recorded_as_changed_fields()
    {
        $this->actingAs($this->manager)->put(route('projects.numbering.update', $this->project), [
            'number_prefix' => 'PKG',
            'number_includes_project_code' => true,
            'number_includes_category' => false,
            'number_separator' => 'slash',
            'number_padding' => 3,
            'number_start' => 100,
            'sub_number_separator' => 'dot',
            'sub_number_padding' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertEquals([
            'number_prefix' => [null, 'PKG'],
            'number_includes_category' => [true, false],
            'number_separator' => ['hyphen', 'slash'],
            'number_padding' => [4, 3],
            'number_start' => [1, 100],
        ], $this->latestEntry()->changes);

        $this->actingAs($this->manager)->put(route('projects.update', $this->project), [
            'name' => $this->project->name, 'code' => 'P100', 'description' => null, 'risk_amber_days' => 10, 'risk_red_days' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(['risk_amber_days' => [7, 10], 'risk_red_days' => [0, 2]], $this->latestEntry()->changes);
    }

    public function test_categories_are_recorded_by_code_and_name()
    {
        $this->actingAs($this->manager)->post(route('projects.categories.store', $this->project), ['code' => 'ELE', 'name' => 'Electrical']);
        $category = $this->project->categories()->sole();
        $this->actingAs($this->manager)->put(route('projects.categories.update', [$this->project, $category]), ['code' => 'ELE', 'name' => 'Electricity']);
        $this->actingAs($this->manager)->delete(route('projects.categories.destroy', [$this->project, $category]));

        $entries = AuditEntry::query()->where('subject_type', 'ppr.project_category')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $entries->pluck('event')->all());
        $this->assertEquals(['name' => ['Electrical', 'Electricity']], $entries[1]->changes);
        $this->assertSame('ELE Electricity', $entries[2]->subject_label);
        $this->assertSame([$this->project->id], $entries->map(fn (AuditEntry $entry) => $entry->getAttribute('project_id'))->unique()->values()->all());
    }

    public function test_moving_the_need_date_records_both_milestones()
    {
        $installed = $this->milestone('Installed / commissioned');

        $this->actingAs($this->manager)->put(route('projects.milestones.update', [$this->project, $installed]), ['is_need_date' => true])
            ->assertSessionHasNoErrors();

        $entries = AuditEntry::query()->where('subject_type', 'ppr.project_milestone')->where('event', 'updated')->orderBy('id')->get();
        $this->assertSame(['Required on site', 'Installed / commissioned'], $entries->pluck('subject_label')->all());
        $this->assertEquals([['is_need_date' => [true, false]], ['is_need_date' => [false, true]]], $entries->pluck('changes')->all());
    }

    public function test_moving_a_milestone_records_the_move_once_not_the_renumbering()
    {
        $offers = $this->milestone('Offers received');

        $this->actingAs($this->manager)->patch(route('projects.milestones.move', [$this->project, $offers]), ['direction' => 'up'])
            ->assertSessionHasNoErrors();

        $entry = $this->latestEntry();
        $this->assertSame(['ppr.project_milestone', 'moved_up', $offers->id, 'Offers received'], [$entry->subject_type, $entry->event, $entry->subject_id, $entry->subject_label]);
        $this->assertSame(1, AuditEntry::query()->where('event', 'like', 'moved%')->count());
        $this->assertSame('Moved up', app(AuditTrail::class)->describe(collect([$entry]))[0]['event']);
    }

    public function test_removing_a_milestone_records_the_dates_each_package_lost_with_it()
    {
        $offers = $this->milestone('Offers received');
        $packages = Package::factory()->count(2)->for($this->project)->create();
        foreach ($packages as $package) {
            PackageMilestone::factory()->for($package)->for($offers, 'projectMilestone')->create(['planned_date' => '2027-03-01', 'forecast_date' => null, 'actual_date' => null, 'lead_days' => 10]);
        }

        $this->actingAs($this->manager)->delete(route('projects.milestones.destroy', [$this->project, $offers]))->assertSessionHasNoErrors();

        $lost = AuditEntry::query()->where('subject_type', 'ppr.package_milestone')->where('event', 'deleted')->orderBy('package_id')->get();
        $this->assertSame($packages->pluck('id')->all(), $lost->map(fn (AuditEntry $entry) => $entry->getAttribute('package_id'))->all());
        $this->assertEquals(['planned_date' => ['2027-03-01', null], 'lead_days' => [10, null]], $lost[0]->changes);
        $this->assertSame('Offers received', $lost[0]->subject_label);
        $this->assertSame(1, AuditEntry::query()->where('subject_type', 'ppr.project_milestone')->where('event', 'deleted')->count());
    }

    public function test_a_new_role_that_takes_a_person_off_packages_is_recorded_on_each_package()
    {
        $owner = $this->member(ProjectRole::PackageOwner, 'Olli Owner');
        $packages = Package::factory()->count(2)->for($this->project)->create(['owner_id' => $owner->id]);
        $member = $this->project->members()->where('user_id', $owner->id)->sole();

        $this->actingAs($this->manager)->patch(route('projects.members.update', [$this->project, $member]), ['role' => 'viewer'])
            ->assertSessionHasNoErrors();

        foreach ($packages as $package) {
            $entry = AuditEntry::query()->where('package_id', $package->id)->where('event', 'updated')->sole();
            $this->assertEquals(['owner_id' => [$owner->id, null]], $entry->changes);
            $this->assertSame("{$package->number} {$package->title}", $entry->subject_label);
        }

        $this->assertEquals(['role' => ['package_owner', 'viewer']], $this->latestEntryOf('ppr.project_member')->changes);
    }

    public function test_a_removed_member_is_recorded_with_who_they_were_and_still_named_in_the_history()
    {
        $buyer = $this->member(ProjectRole::Buyer, 'Bea Buyer');
        $member = $this->project->members()->where('user_id', $buyer->id)->sole();

        $this->actingAs($this->manager)->delete(route('projects.members.destroy', [$this->project, $member]))->assertSessionHasNoErrors();

        $removal = $this->latestEntryOf('ppr.project_member');
        $this->assertSame(['deleted', $member->id], [$removal->event, $removal->subject_id]);
        $this->assertEquals(['user_id' => [$buyer->id, null], 'role' => ['buyer', null]], $removal->changes);
        $this->assertNull(ProjectMember::query()->find($member->id));

        $this->actingAs($this->manager);
        $described = app(AuditTrail::class)->describe(AuditEntry::query()->where('subject_type', 'ppr.project_member')->orderBy('id')->get());

        $this->assertSame(['Maria Manager', 'Bea Buyer', 'Bea Buyer'], array_column(array_column($described, 'subject'), 'name'));
        $this->assertSame('Removed', $described[2]['event']);
        $this->assertSame(['Person', 'Bea Buyer', null], [$described[2]['changes'][0]['field'], $described[2]['changes'][0]['old'], $described[2]['changes'][0]['new']]);
    }

    public function test_the_company_risk_warnings_are_recorded_when_they_change_for_admins_to_see()
    {
        $this->actingAs($this->admin)->put(route('admin.risk-warnings.update'), ['risk_amber_days' => 14, 'risk_red_days' => 3])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.risk-warnings.update'), ['risk_amber_days' => 14, 'risk_red_days' => 3])->assertSessionHasNoErrors();

        $entry = AuditEntry::query()->where('subject_type', 'ppr.settings')->sole();
        $this->assertSame(['updated', $this->admin->id], [$entry->event, $entry->actor_user_id]);
        $this->assertEquals(['risk_amber_days' => [7, 14], 'risk_red_days' => [0, 3]], $entry->changes);

        // Only admins change them, so only admins see the changes.
        $this->assertSame(1, AuditEntry::query()->visibleTo($this->admin)->where('subject_type', 'ppr.settings')->count());
        $this->assertSame(0, AuditEntry::query()->visibleTo($this->manager)->where('subject_type', 'ppr.settings')->count());
    }

    private function milestone(string $name): ProjectMilestone
    {
        return $this->project->milestones()->where('name', $name)->sole();
    }

    private function member(ProjectRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $membership = $this->project->members()->make(['role' => $role]);
        $membership->user_id = $user->id;
        $membership->save();

        return $user;
    }

    private function latestEntry(): AuditEntry
    {
        return AuditEntry::query()->orderByDesc('id')->firstOrFail();
    }

    private function latestEntryOf(string $subjectType): AuditEntry
    {
        return AuditEntry::query()->where('subject_type', $subjectType)->orderByDesc('id')->firstOrFail();
    }
}
