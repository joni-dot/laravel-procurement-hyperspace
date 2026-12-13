<?php

namespace Tests\Feature\Ppr\Projects;

use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Http\Controllers\Projects\ProjectController;
use App\Modules\Ppr\Models\Project;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The order of the project list comes from the address and the hidden columns from the person's own
 * saved choice. Only the columns the controller allows become SQL; anything else means the default.
 */
class ProjectListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_can_be_sorted_by_code_name_and_members_count_in_both_directions()
    {
        $user = User::factory()->create();
        Project::factory()->withMember($user)->withMember(User::factory()->create())->withMember(User::factory()->create())
            ->create(['name' => 'Beta', 'code' => 'P2']);
        Project::factory()->withMember($user)
            ->create(['name' => 'Alpha', 'code' => 'P3']);
        Project::factory()->withMember($user)->withMember(User::factory()->create())
            ->create(['name' => 'Gamma', 'code' => 'P1']);

        $expected = [
            'code' => ['Gamma', 'Beta', 'Alpha'],
            'name' => ['Alpha', 'Beta', 'Gamma'],
            'members_count' => ['Alpha', 'Gamma', 'Beta'],
        ];

        foreach ($expected as $column => $ascending) {
            $this->actingAs($user)
                ->get(route('projects.index', ['sort' => $column, 'direction' => 'asc']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('projects.data', fn ($data) => $data->pluck('name')->all() === $ascending)
                    ->where('filters.sort', ['column' => $column, 'direction' => 'asc']));

            $this->actingAs($user)
                ->get(route('projects.index', ['sort' => $column, 'direction' => 'desc']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('projects.data', fn ($data) => $data->pluck('name')->all() === array_reverse($ascending))
                    ->where('filters.sort', ['column' => $column, 'direction' => 'desc']));
        }
    }

    public function test_an_admin_sorts_by_your_role_as_the_column_shows_it_with_descending_the_exact_reverse()
    {
        $admin = User::factory()->admin()->create();
        Project::factory()->withMember($admin, ProjectRole::Viewer)->create(['name' => 'Viewing']);
        Project::factory()->create(['name' => 'Admin only one']);
        Project::factory()->withMember($admin, ProjectRole::Buyer)->create(['name' => 'Buying']);
        Project::factory()->withMember($admin, ProjectRole::ProjectManager)->create(['name' => 'Managing']);
        Project::factory()->create(['name' => 'Admin only two']);
        Project::factory()->withMember($admin, ProjectRole::PackageOwner)->create(['name' => 'Owning']);

        // "Admin" comes before "Admin (Buyer)", as in the column.
        $ascending = [
            ['Admin only one', 'Admin'],
            ['Admin only two', 'Admin'],
            ['Buying', 'Admin (Buyer)'],
            ['Owning', 'Admin (Package owner)'],
            ['Managing', 'Admin (Project manager)'],
            ['Viewing', 'Admin (Viewer)'],
        ];

        foreach (['asc' => $ascending, 'desc' => array_reverse($ascending)] as $direction => $rows) {
            $this->actingAs($admin)
                ->get(route('projects.index', ['sort' => 'my_role', 'direction' => $direction]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('projects.data', fn ($data) => $data->map(fn ($row) => [$row['name'], $row['myRole']])->all() === $rows));
        }
    }

    public function test_someone_who_is_not_an_admin_sorts_by_their_project_role_in_both_directions()
    {
        $member = User::factory()->create();
        Project::factory()->withMember($member, ProjectRole::Viewer)->create(['name' => 'Viewing']);
        Project::factory()->withMember($member, ProjectRole::Buyer)->create(['name' => 'Buying']);
        Project::factory()->withMember($member, ProjectRole::ProjectManager)->create(['name' => 'Managing']);
        Project::factory()->create(['name' => 'Not a member']);

        $ascending = ['Buying', 'Managing', 'Viewing'];

        foreach (['asc' => $ascending, 'desc' => array_reverse($ascending)] as $direction => $names) {
            $this->actingAs($member)
                ->get(route('projects.index', ['sort' => 'my_role', 'direction' => $direction]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('projects.data', fn ($data) => $data->pluck('name')->all() === $names));
        }
    }

    public function test_your_role_shows_a_company_admin_as_admin_with_their_project_role_in_brackets()
    {
        $admin = User::factory()->admin()->create();
        Project::factory()->withMember($admin, ProjectRole::PackageOwner)->create(['name' => 'Owning']);
        Project::factory()->create(['name' => 'Not a member']);

        $this->actingAs($admin)
            ->get(route('projects.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.data.0.name', 'Not a member')
                ->where('projects.data.0.myRole', 'Admin')
                ->where('projects.data.1.name', 'Owning')
                ->where('projects.data.1.myRole', 'Admin (Package owner)'));
    }

    public function test_your_role_shows_only_the_project_role_of_someone_who_is_not_a_company_admin()
    {
        foreach ([User::factory()->buyer()->create(), User::factory()->create()] as $member) {
            Project::factory()->withMember($member, ProjectRole::ProjectManager)->create();

            $this->actingAs($member)
                ->get(route('projects.index'))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('projects.data', 1)
                    ->where('projects.data.0.myRole', 'Project manager'));
        }
    }

    public function test_an_unknown_sort_column_or_direction_means_the_default_order()
    {
        $user = User::factory()->create();
        Project::factory()->withMember($user)->create(['name' => 'Beta']);
        Project::factory()->withMember($user)->create(['name' => 'Alpha']);

        foreach ([
            ['sort' => 'id', 'direction' => 'desc'],
            ['sort' => 'name; drop table projects', 'direction' => 'asc'],
            ['sort' => 'name', 'direction' => 'sideways'],
            ['sort' => ['name'], 'direction' => ['desc']],
        ] as $query) {
            $this->actingAs($user)
                ->get(route('projects.index', $query))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('projects.data.0.name', 'Alpha')
                    ->where('filters.sort', ['column' => 'name', 'direction' => 'asc']));
        }
    }

    public function test_the_order_is_kept_while_searching()
    {
        $user = User::factory()->create();
        Project::factory()->withMember($user)->create(['name' => 'Harbour crane', 'code' => 'H1']);
        Project::factory()->withMember($user)->create(['name' => 'Harbour pier', 'code' => 'H2']);
        Project::factory()->withMember($user)->create(['name' => 'Paper mill', 'code' => 'P1']);

        $this->actingAs($user)
            ->get(route('projects.index', ['search' => 'harbour', 'sort' => 'code', 'direction' => 'desc']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.data', fn ($data) => $data->pluck('code')->all() === ['H2', 'H1'])
                ->where('filters.search', 'harbour')
                ->where('filters.sort', ['column' => 'code', 'direction' => 'desc']));
    }

    public function test_hidden_columns_come_from_this_persons_own_saved_choice()
    {
        $user = User::factory()->create();
        $user->tableSettings()->create(['table_key' => ProjectController::TABLE_KEY, 'hidden_columns' => ['code']]);
        User::factory()->create()->tableSettings()->create(['table_key' => ProjectController::TABLE_KEY, 'hidden_columns' => ['members_count']]);

        $this->actingAs($user)
            ->get(route('projects.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', ['code']));

        $this->actingAs(User::factory()->create())
            ->get(route('projects.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }
}
