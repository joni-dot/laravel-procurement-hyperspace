<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Models\UserTableSetting;
use App\Modules\Srm\Http\Controllers\Suppliers\SupplierController;
use App\Modules\Srm\Models\Supplier;
use App\Tables\ColumnSettings;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The columns a person hides in a list table are remembered per account and come back on every page
 * load. They are the person's own: nobody else's choice is used, and nothing but column names is stored.
 */
class TableColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_out_visitor_cannot_save_table_columns()
    {
        $this->put(route('table-columns.update', SupplierController::TABLE_KEY), ['hidden_columns' => ['status']])
            ->assertRedirect(route('login'));

        $this->assertSame(0, UserTableSetting::query()->count());
    }

    public function test_hidden_columns_are_saved_per_account_and_sent_with_the_list()
    {
        $user = User::factory()->create();
        Supplier::factory()->create();

        $this->actingAs($user)
            ->from(route('suppliers.index'))
            ->put(route('table-columns.update', SupplierController::TABLE_KEY), ['hidden_columns' => ['status', 'categories']])
            ->assertRedirect(route('suppliers.index'));

        $this->get(route('suppliers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('hiddenColumns', ['status', 'categories']));

        $this->actingAs($user)
            ->put(route('table-columns.update', SupplierController::TABLE_KEY), ['hidden_columns' => []]);

        $this->assertSame(1, $user->tableSettings()->count());
        $this->get(route('suppliers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    /**
     * @param  callable(): User  $makeUser
     */
    #[DataProvider('roles')]
    public function test_every_signed_in_role_saves_its_own_columns(callable $makeUser)
    {
        $user = $makeUser();

        $this->actingAs($user)
            ->put(route('table-columns.update', SupplierController::TABLE_KEY), ['hidden_columns' => ['status']])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(['status'], $user->tableSettings()->sole()->hidden_columns);
    }

    /**
     * @return array<string, array{callable(): User}>
     */
    public static function roles(): array
    {
        return [
            'viewer' => [fn () => User::factory()->create()],
            'buyer' => [fn () => User::factory()->buyer()->create()],
            'admin' => [fn () => User::factory()->admin()->create()],
            'platform admin' => [fn () => User::factory()->platformAdmin()->withTwoFactor()->create()],
        ];
    }

    public function test_a_deactivated_account_cannot_save_table_columns()
    {
        $user = User::factory()->deactivated()->create();

        $this->actingAs($user)
            ->put(route('table-columns.update', SupplierController::TABLE_KEY), ['hidden_columns' => ['status']]);

        $this->assertSame(0, UserTableSetting::query()->count());
    }

    public function test_another_persons_choice_is_not_used()
    {
        $other = User::factory()->create();
        $other->tableSettings()->create(['table_key' => SupplierController::TABLE_KEY, 'hidden_columns' => ['status']]);

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    public function test_a_choice_for_another_table_is_not_used()
    {
        $user = User::factory()->create();
        $user->tableSettings()->create(['table_key' => 'ppr.projects', 'hidden_columns' => ['status']]);

        $this->actingAs($user)
            ->get(route('suppliers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hiddenColumns', []));
    }

    public function test_only_a_list_of_column_names_is_accepted()
    {
        $user = User::factory()->create();

        foreach ([
            [],
            ['hidden_columns' => 'status'],
            ['hidden_columns' => ['Status']],
            ['hidden_columns' => ['status; drop table users']],
            ['hidden_columns' => [['nested' => 'status']]],
            ['hidden_columns' => ['status', 'status']],
            ['hidden_columns' => [str_repeat('a', 41)]],
            ['hidden_columns' => array_map(fn (int $n) => "column_{$n}", range(1, ColumnSettings::MAX_HIDDEN_COLUMNS + 1))],
        ] as $input) {
            $this->actingAs($user)
                ->put(route('table-columns.update', SupplierController::TABLE_KEY), $input)
                ->assertSessionHasErrors();
        }

        $this->assertSame(0, UserTableSetting::query()->count());
    }

    public function test_a_table_name_of_an_unexpected_shape_is_not_found()
    {
        $user = User::factory()->create();

        foreach (['suppliers', 'Srm.Suppliers', 'srm.suppliers.', 'srm..suppliers', 'srm/suppliers', 'a.b.c.d.e', str_repeat('a', 30).'.'.str_repeat('b', 30)] as $tableKey) {
            $this->actingAs($user)
                ->put('/settings/tables/'.$tableKey, ['hidden_columns' => []])
                ->assertNotFound();
        }

        $this->assertSame(0, UserTableSetting::query()->count());
    }

    public function test_a_person_cannot_fill_the_database_with_tables_that_do_not_exist()
    {
        $user = User::factory()->create();

        foreach (range(1, ColumnSettings::MAX_TABLES_PER_USER) as $n) {
            $user->tableSettings()->create(['table_key' => "made.up_{$n}", 'hidden_columns' => []]);
        }

        $this->actingAs($user)
            ->put(route('table-columns.update', 'made.up_51'), ['hidden_columns' => ['status']])
            ->assertSessionHasErrors('hidden_columns');

        // A table that already has a setting can still be changed.
        $this->actingAs($user)
            ->put(route('table-columns.update', 'made.up_1'), ['hidden_columns' => ['status']])
            ->assertSessionHasNoErrors();

        $this->assertSame(ColumnSettings::MAX_TABLES_PER_USER, $user->tableSettings()->count());
    }

    public function test_asking_a_list_page_for_the_hidden_columns_alone_does_not_run_the_list_query()
    {
        Supplier::factory()->count(3)->create();
        $this->actingAs(User::factory()->create());

        DB::enableQueryLog();
        $this->get(route('suppliers.index'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'srm/suppliers/Index',
            'X-Inertia-Partial-Data' => 'hiddenColumns',
        ])->assertOk()->assertJsonPath('props.hiddenColumns', []);

        $tables = array_map(fn (array $query) => $query['query'], DB::getQueryLog());
        $this->assertSame([], array_values(array_filter($tables, fn (string $sql) => str_contains($sql, '"suppliers"'))), 'The list was queried although only the hidden columns were asked for.');
    }

    public function test_the_hidden_columns_of_several_tables_come_in_one_query()
    {
        $user = User::factory()->create();
        $user->tableSettings()->create(['table_key' => 'srm.contracts', 'hidden_columns' => ['value']]);

        $this->assertSame(
            ['srm.contracts' => ['value'], 'srm.certificates' => []],
            app(ColumnSettings::class)->hiddenColumnsFor($user, ['srm.contracts', 'srm.certificates']),
        );
    }
}
