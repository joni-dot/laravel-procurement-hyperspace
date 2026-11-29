<?php

namespace Tests\Feature\Platform;

use App\Auth\StrongSignIn;
use App\Http\Controllers\Platform\CompanyController;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The platform's companies list can be ordered by the columns the address names, and shows the
 * columns the platform admin chose to keep. Only the column key comes from the address; what it
 * means is written in the controller, so nothing typed there reaches the query.
 */
class CompaniesListSortingTest extends TestCase
{
    use RefreshDatabase;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->create();
        // Platform pages ask for the password again unless it was entered recently.
        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $this->platformAdmin->id]);
    }

    public function test_the_list_can_be_sorted_by_each_sortable_column_in_both_directions()
    {
        $this->threeCompanies();

        $expected = [
            'name' => ['Alpha', 'Beta', 'Gamma'],
            'slug' => ['Gamma', 'Alpha', 'Beta'],
            // Active companies first, then the suspended one.
            'status' => ['Beta', 'Gamma', 'Alpha'],
            'members' => ['Alpha', 'Gamma', 'Beta'],
            'created_at' => ['Beta', 'Gamma', 'Alpha'],
        ];

        foreach ($expected as $column => $ascending) {
            $this->actingAs($this->platformAdmin)
                ->get(route('platform.companies.index', ['sort' => $column, 'direction' => 'asc']))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('companies.data', fn ($data) => $data->pluck('name')->all() === $ascending)
                    ->where('filters.sort', ['column' => $column, 'direction' => 'asc']));

            $this->get(route('platform.companies.index', ['sort' => $column, 'direction' => 'desc']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('companies.data', fn ($data) => $data->pluck('name')->all() === array_reverse($ascending))
                    ->where('filters.sort', ['column' => $column, 'direction' => 'desc']));
        }
    }

    public function test_an_unknown_sort_column_or_direction_means_the_default_order()
    {
        $this->threeCompanies();

        foreach ([
            ['sort' => 'is_demo', 'direction' => 'desc'],
            ['sort' => 'name; drop table companies', 'direction' => 'asc'],
            ['sort' => 'name', 'direction' => 'sideways'],
            ['sort' => ['name'], 'direction' => ['desc']],
        ] as $query) {
            $this->actingAs($this->platformAdmin)
                ->get(route('platform.companies.index', $query))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('companies.data.0.name', 'Alpha')
                    ->where('companies.data.2.name', 'Gamma')
                    ->where('filters.sort', ['column' => 'name', 'direction' => 'asc']));
        }
    }

    public function test_the_hidden_columns_are_the_platform_admins_own_choice()
    {
        $this->platformAdmin->tableSettings()->create(['table_key' => CompanyController::TABLE_KEY, 'hidden_columns' => ['created_at']]);
        $other = User::factory()->platformAdmin()->create();
        $other->tableSettings()->create(['table_key' => CompanyController::TABLE_KEY, 'hidden_columns' => ['slug', 'members']]);

        $this->actingAs($this->platformAdmin)
            ->get(route('platform.companies.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', ['created_at']));

        $this->platformAdmin->tableSettings()->delete();
        $this->get(route('platform.companies.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    public function test_a_sorted_list_runs_the_same_queries_as_the_default_order_however_many_companies_there_are()
    {
        $this->threeCompanies();

        $default = $this->countQueriesOfTheList([]);
        $sorted = $this->countQueriesOfTheList(['sort' => 'members', 'direction' => 'desc']);
        $this->assertSame($default, $sorted);

        foreach (Company::factory()->count(10)->create() as $company) {
            Membership::factory()->count(2)->create(['company_id' => $company->id]);
        }

        $this->assertSame($sorted, $this->countQueriesOfTheList(['sort' => 'created_at', 'direction' => 'desc']));
    }

    /**
     * Three companies whose names, addresses, statuses, member counts and ages each give a different order.
     */
    private function threeCompanies(): void
    {
        User::factory()->count(2)->create();
        $this->company->forceFill(['name' => 'Beta', 'slug' => 'zeta', 'created_at' => now()->subDays(3)])->save();

        Company::factory()->suspended()->create(['name' => 'Alpha', 'slug' => 'mid', 'created_at' => now()->subDay()]);

        $gamma = Company::factory()->create(['name' => 'Gamma', 'slug' => 'alpha', 'created_at' => now()->subDays(2)]);
        Membership::factory()->create(['company_id' => $gamma->id]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function countQueriesOfTheList(array $query): int
    {
        // Each request then starts the same way: inside a company, which the platform pages leave.
        $this->enterCompany($this->company);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->platformAdmin)->get(route('platform.companies.index', $query))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
