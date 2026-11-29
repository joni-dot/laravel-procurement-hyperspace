<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Http\Controllers\Admin\MembershipController;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The company's Users page can be ordered by the columns the address names, and shows the columns
 * the admin chose to keep. Only the column key comes from the address; what it means is written in
 * the controller, so nothing typed there reaches the query.
 */
class MembersListSortingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_can_be_sorted_by_each_sortable_column_in_both_directions()
    {
        $admin = $this->membersInEveryRole();

        $expected = [
            'name' => ['Ada Admin', 'Bo Viewer', 'Cy Buyer', 'Dee Invited'],
            'email' => ['Cy Buyer', 'Dee Invited', 'Bo Viewer', 'Ada Admin'],
            'role' => ['Ada Admin', 'Cy Buyer', 'Bo Viewer', 'Dee Invited'],
        ];

        foreach ($expected as $column => $ascending) {
            $this->actingAs($admin)
                ->get(route('admin.users.index', ['sort' => $column, 'direction' => 'asc']))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('users.data', fn ($data) => $data->pluck('name')->all() === $ascending)
                    ->where('filters.sort', ['column' => $column, 'direction' => 'asc']));

            $this->get(route('admin.users.index', ['sort' => $column, 'direction' => 'desc']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('users.data', fn ($data) => $data->pluck('name')->all() === array_reverse($ascending))
                    ->where('filters.sort', ['column' => $column, 'direction' => 'desc']));
        }
    }

    public function test_an_unknown_sort_column_or_direction_means_the_default_order()
    {
        $admin = $this->membersInEveryRole();

        foreach ([
            // The status is worked out in PHP, so the list can't be ordered by it.
            ['sort' => 'status', 'direction' => 'desc'],
            ['sort' => 'name; drop table memberships', 'direction' => 'asc'],
            ['sort' => 'name', 'direction' => 'sideways'],
            ['sort' => ['name'], 'direction' => ['desc']],
        ] as $query) {
            $this->actingAs($admin)
                ->get(route('admin.users.index', $query))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('users.data.0.name', 'Ada Admin')
                    ->where('users.data.3.name', 'Dee Invited')
                    ->where('filters.sort', ['column' => 'name', 'direction' => 'asc']));
        }
    }

    public function test_the_order_is_kept_while_searching_and_paging()
    {
        $admin = $this->membersInEveryRole();

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['search' => 'e', 'sort' => 'email', 'direction' => 'desc']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('users.data.0.name', 'Ada Admin')
                ->where('filters.search', 'e')
                ->where('filters.sort', ['column' => 'email', 'direction' => 'desc'])
                ->where('users.first_page_url', fn ($url) => str_contains((string) $url, 'sort=email') && str_contains((string) $url, 'direction=desc')));
    }

    public function test_the_hidden_columns_are_the_admins_own_choice()
    {
        $admin = User::factory()->admin()->create();
        $admin->tableSettings()->create(['table_key' => MembershipController::TABLE_KEY, 'hidden_columns' => ['email']]);
        $other = User::factory()->admin()->create();
        $other->tableSettings()->create(['table_key' => MembershipController::TABLE_KEY, 'hidden_columns' => ['role', 'status']]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', ['email']));

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.users.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    public function test_a_sorted_list_runs_the_same_queries_as_the_default_order_however_many_members_there_are()
    {
        $admin = $this->membersInEveryRole();
        // The first visit also remembers the company as the admin's last one.
        $this->actingAs($admin)->get(route('admin.users.index'));

        $default = $this->countQueries(fn () => $this->get(route('admin.users.index'))->assertOk());
        $sorted = $this->countQueries(fn () => $this->get(route('admin.users.index', ['sort' => 'email', 'direction' => 'desc']))->assertOk());
        $this->assertSame($default, $sorted);

        User::factory()->count(30)->create();
        $manyMembers = $this->countQueries(fn () => $this->get(route('admin.users.index', ['sort' => 'role', 'direction' => 'desc']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('users.data', 25)));
        $this->assertSame($sorted, $manyMembers);
    }

    /**
     * An admin, a viewer, a buyer and an invited person, whose names, addresses and roles each give a
     * different order. The invited person's own account is named so that ordering by it would show:
     * the company knows them only by what the inviter typed.
     */
    private function membersInEveryRole(): User
    {
        $admin = User::factory()->admin()->create(['name' => 'Ada Admin', 'email' => 'zoe@example.com']);
        User::factory()->create(['name' => 'Bo Viewer', 'email' => 'mia@example.com']);
        User::factory()->buyer()->create(['name' => 'Cy Buyer', 'email' => 'ann@example.com']);
        Membership::factory()->invited()->create([
            'company_id' => $this->company->id,
            'user_id' => User::factory()->withoutCompany()->create(['name' => 'Aaa Account', 'email' => 'aaa@example.com'])->id,
            'role' => Role::Viewer,
            'known_name' => 'Dee Invited',
            'known_email' => 'dee@example.com',
        ]);

        return $admin;
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
