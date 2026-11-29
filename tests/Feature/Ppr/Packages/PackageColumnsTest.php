<?php

namespace Tests\Feature\Ppr\Packages;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Http\Controllers\Projects\PackageController;
use App\Modules\Ppr\Models\Project;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\LoadsPackageTree;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The package list's choice of columns. The order itself is worked out in the page, from the whole tree,
 * so the server only sends the person's hidden columns.
 */
class PackageColumnsTest extends TestCase
{
    use LoadsPackageTree, RefreshDatabase;

    private User $viewer;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = User::factory()->create();
        $this->project = Project::factory()->withMember($this->viewer, ProjectRole::Viewer)->create(['number_includes_category' => false]);
        app(CreatePackage::class)->handle($this->project, 'Transformer', null);
    }

    public function test_the_hidden_columns_come_with_the_page_and_are_saved_per_account()
    {
        $this->viewer->tableSettings()->create(['table_key' => PackageController::TABLE_KEY, 'hidden_columns' => ['owner', 'float']]);

        $this->actingAs($this->viewer)
            ->get(route('projects.packages.index', $this->project))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('hiddenColumns', ['owner', 'float'])
                ->missing('packages'));

        $this->actingAs($this->viewer)
            ->from(route('projects.packages.index', $this->project))
            ->put(route('table-columns.update', PackageController::TABLE_KEY), ['hidden_columns' => ['buyer']])
            ->assertRedirect(route('projects.packages.index', $this->project));

        $this->actingAs($this->viewer)
            ->get(route('projects.packages.index', $this->project))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', ['buyer']));
    }

    public function test_another_persons_choice_and_another_tables_choice_are_not_used()
    {
        $other = User::factory()->create();
        $other->tableSettings()->create(['table_key' => PackageController::TABLE_KEY, 'hidden_columns' => ['owner']]);
        $this->viewer->tableSettings()->create(['table_key' => 'ppr.projects', 'hidden_columns' => ['members']]);

        $this->actingAs($this->viewer)
            ->get(route('projects.packages.index', $this->project))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    public function test_the_trees_own_reload_does_not_read_the_column_choice()
    {
        $this->viewer->tableSettings()->create(['table_key' => PackageController::TABLE_KEY, 'hidden_columns' => ['owner']]);

        $queries = $this->queriesOf(fn () => $this->actingAs($this->viewer)->getPackageTree($this->project)
            ->assertInertia(fn (AssertableInertia $page) => $page->has('packages', 1)->missing('hiddenColumns')));

        $this->assertEmpty(preg_grep('/user_table_settings/', $queries));
    }

    public function test_the_page_reads_the_column_choice_in_one_query_whether_or_not_one_is_saved()
    {
        // The first visit also records the company as the person's last used one; later visits don't.
        $this->actingAs($this->viewer)->get(route('projects.packages.index', $this->project))->assertOk();
        $withoutChoice = $this->queriesOf(fn () => $this->actingAs($this->viewer)->get(route('projects.packages.index', $this->project))->assertOk());

        $this->viewer->tableSettings()->create(['table_key' => PackageController::TABLE_KEY, 'hidden_columns' => ['owner', 'buyer', 'type']]);
        $withChoice = $this->queriesOf(fn () => $this->actingAs($this->viewer)->get(route('projects.packages.index', $this->project))->assertOk());

        $this->assertCount(1, preg_grep('/user_table_settings/', $withoutChoice));
        $this->assertCount(count($withoutChoice), $withChoice);
    }

    /**
     * @return list<string>
     */
    private function queriesOf(callable $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }
}
