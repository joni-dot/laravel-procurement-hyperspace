<?php

namespace Tests\Feature\Ppr\Audit;

use App\Models\Setting;
use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Enums\SettingKey;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A package's history is for everyone who may open the package; the whole project's history only for its
 * project managers and the company's admins (README "Audit log"). Neither shows anything of another project.
 */
class ProjectHistoryPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Project $project;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->project = Project::factory()->withMember($this->manager, ProjectRole::ProjectManager)->create();
        $this->package = Package::factory()->for($this->project)->create(['title' => 'Transformer']);
    }

    /**
     * @return array<string, array{ProjectRole}>
     */
    public static function rolesBelowManager(): array
    {
        return [
            'buyer' => [ProjectRole::Buyer],
            'package owner' => [ProjectRole::PackageOwner],
            'viewer' => [ProjectRole::Viewer],
        ];
    }

    public function test_project_managers_and_admins_see_the_whole_projects_history()
    {
        foreach ([$this->manager, User::factory()->admin()->create()] as $reader) {
            $this->actingAs($reader)
                ->get(route('projects.history', $this->project))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('ppr/projects/History')
                    ->where('project.can.viewHistory', true)
                    ->where('history.data', fn ($entries) => collect($entries)->pluck('subject.type')->sort()->values()->all() === ['Package', 'Project', 'Project member']));
        }
    }

    #[DataProvider('rolesBelowManager')]
    public function test_other_project_members_get_no_project_history_but_do_get_each_packages_history(ProjectRole $role)
    {
        $member = $this->member($role);

        $this->actingAs($member)->get(route('projects.history', $this->project))->assertForbidden();
        $this->actingAs($member)
            ->get(route('projects.packages.show', [$this->project, $this->package]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('project.can.viewHistory', false));

        $this->actingAs($member)
            ->get(route('projects.packages.history', [$this->project, $this->package]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ppr/projects/packages/History')
                ->where('package.title', 'Transformer')
                ->has('history.data', 1)
                ->where('history.data.0.subject.name', "{$this->package->number} Transformer"));
    }

    public function test_people_outside_the_project_get_neither_history_whatever_their_company_role()
    {
        foreach ([User::factory()->buyer()->create(), User::factory()->create()] as $outsider) {
            $this->actingAs($outsider)->get(route('projects.history', $this->project))->assertForbidden();
            $this->actingAs($outsider)->get(route('projects.packages.history', [$this->project, $this->package]))->assertForbidden();
        }
    }

    public function test_a_package_of_another_project_is_not_found_through_this_projects_address()
    {
        $other = Package::factory()->create();

        $this->actingAs($this->manager)->get(route('projects.packages.history', [$this->project, $other]))->assertNotFound();
    }

    public function test_a_packages_history_has_its_own_details_dates_and_suppliers_only()
    {
        $this->actingAs($this->manager);
        $sibling = Package::factory()->for($this->project)->create();
        PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active()->create(['name' => 'Acme Oy']))->create();
        $this->package->forceFill(['title' => 'Main transformer'])->save();
        $sibling->forceFill(['title' => 'Elsewhere'])->save();

        $this->get(route('projects.packages.history', [$this->project, $this->package]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('history.data', 3)
                ->where('history.data.0.event', 'Updated')
                ->where('history.data.0.actor.type', 'user')
                ->where('history.data.0.changes.0', ['field' => 'Title', 'type' => 'text', 'old' => 'Transformer', 'new' => 'Main transformer'])
                ->where('history.data.0.subject.url', route('projects.packages.show', [$this->project, $this->package], absolute: false))
                ->where('history.data.1.subject.type', 'Supplier on the package')
                ->where('history.data.1.subject.name', 'Acme Oy'));
    }

    public function test_the_project_history_leaves_out_other_projects_and_the_company_settings()
    {
        $this->actingAs(User::factory()->admin()->create());
        $other = Project::factory()->create();
        Package::factory()->for($other)->create();
        $this->put(route('admin.risk-warnings.update'), ['risk_amber_days' => 20, 'risk_red_days' => 5])->assertSessionHasNoErrors();
        $this->assertSame('20', Setting::get(SettingKey::RiskAmberDays));

        $this->get(route('projects.history', $this->project))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('history.data', 3));
    }

    public function test_each_page_takes_the_same_queries_with_2_or_20_entries()
    {
        $people = collect([ProjectRole::Buyer, ProjectRole::PackageOwner, ProjectRole::Buyer])->map(fn (ProjectRole $role) => $this->member($role));
        $supplier = Supplier::factory()->active()->create();
        $pages = [route('projects.history', $this->project), route('projects.packages.history', [$this->project, $this->package])];
        $this->addChanges(2, $people, $supplier);
        $this->actingAs($this->manager)->get($pages[0]);

        $few = array_map(fn (string $page) => $this->countQueries(fn () => $this->actingAs($this->manager)->get($page)->assertOk()), $pages);
        $this->addChanges(20, $people, $supplier);
        $many = array_map(fn (string $page) => $this->countQueries(fn () => $this->actingAs($this->manager)->get($page)->assertOk()), $pages);

        $this->assertSame($few, $many);
    }

    /**
     * Changes of every kind the pages name: people as actors and in fields, references and live names.
     *
     * @param  Collection<int, User>  $people
     */
    private function addChanges(int $count, $people, Supplier $supplier): void
    {
        foreach (range(1, $count) as $number) {
            $person = $people[$number % $people->count()];
            $this->actingAs($person);
            $this->package->forceFill(['title' => "Transformer {$number}", 'owner_id' => $number % 2 === 0 ? null : $people[1]->id])->save();
        }

        $this->actingAs($this->manager);
        $candidate = PackageSupplier::query()->where('package_id', $this->package->id)->first()
            ?? (new PackageSupplier)->forceFill(['package_id' => $this->package->id, 'supplier_id' => $supplier->id]);
        $candidate->forceFill(['status' => $count % 2 === 0 ? 'declined' : 'asked'])->save();
    }

    private function member(ProjectRole $role): User
    {
        $user = User::factory()->create();
        $this->project->members()->make(['role' => $role])->user()->associate($user)->save();

        return $user;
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
