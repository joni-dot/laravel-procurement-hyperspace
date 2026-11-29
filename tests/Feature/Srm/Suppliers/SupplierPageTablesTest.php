<?php

namespace Tests\Feature\Srm\Suppliers;

use App\Models\User;
use App\Modules\Srm\Http\Controllers\Suppliers\SupplierController;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The contract and certificate tables on the supplier page: the person's hidden columns come with the
 * page, for both tables at once, and only their own.
 */
class SupplierPageTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_sends_the_hidden_columns_of_both_tables()
    {
        $supplier = Supplier::factory()->create();
        $user = User::factory()->buyer()->create();
        $user->tableSettings()->create(['table_key' => SupplierController::CONTRACTS_TABLE_KEY, 'hidden_columns' => ['value']]);
        $user->tableSettings()->create(['table_key' => SupplierController::CERTIFICATES_TABLE_KEY, 'hidden_columns' => ['file_name', 'status']]);
        // Neither another table's choice nor another person's is used.
        $user->tableSettings()->create(['table_key' => SupplierController::TABLE_KEY, 'hidden_columns' => ['location']]);
        User::factory()->buyer()->create()->tableSettings()->create(['table_key' => SupplierController::CONTRACTS_TABLE_KEY, 'hidden_columns' => ['health']]);

        $this->actingAs($user)
            ->get(route('suppliers.show', $supplier))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('hiddenColumns', [
                    'srm.contracts' => ['value'],
                    'srm.certificates' => ['file_name', 'status'],
                ]));
    }

    public function test_someone_without_saved_columns_gets_empty_lists_for_both_tables()
    {
        $supplier = Supplier::factory()->create();

        $this->actingAs(User::factory()->buyer()->create())
            ->get(route('suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('hiddenColumns', ['srm.contracts' => [], 'srm.certificates' => []]));
    }

    public function test_a_viewer_gets_column_settings_but_still_no_contract_data()
    {
        $supplier = Supplier::factory()->create();
        Contract::factory()->for($supplier)->create(['title' => 'Very secret agreement']);

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.show', $supplier))
            ->assertOk()
            ->assertDontSee('Very secret agreement')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('supplier.contracts', [])
                ->where('can.viewContracts', false)
                ->where('hiddenColumns', ['srm.contracts' => [], 'srm.certificates' => []]));
    }

    public function test_the_hidden_columns_cost_one_query_and_the_page_does_not_grow_with_the_rows()
    {
        $supplier = Supplier::factory()->create();
        Contract::factory()->for($supplier)->create();
        Certificate::factory()->for($supplier)->create();
        $this->actingAs(User::factory()->buyer()->create());

        // The first visit also remembers the company as the person's last one; count from the second.
        $this->queriesForPage($supplier);
        $withOne = $this->queriesForPage($supplier);

        Contract::factory()->for($supplier)->count(10)->create();
        Certificate::factory()->for($supplier)->count(10)->create();

        $this->assertSame($withOne, $this->queriesForPage($supplier));
        // 24 for the page before the tables' column settings, which add one query for both tables.
        $this->assertLessThanOrEqual(25, $withOne);
    }

    private function queriesForPage(Supplier $supplier): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('suppliers.show', $supplier))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
