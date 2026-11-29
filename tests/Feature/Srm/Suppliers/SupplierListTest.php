<?php

namespace Tests\Feature\Srm\Suppliers;

use App\Models\User;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class SupplierListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_it_lists_current_suppliers_alphabetically()
    {
        Supplier::factory()->create(['name' => 'Beta Oy']);
        Supplier::factory()->create(['name' => 'Alpha Ab']);
        Supplier::factory()->archived()->create(['name' => 'Archived Ltd']);

        $this->get(route('suppliers.index'))
            ->assertInertia(fn ($page) => $page
                ->component('srm/suppliers/Index')
                ->has('suppliers.data', 2)
                ->where('suppliers.data.0.name', 'Alpha Ab')
                ->where('suppliers.data.1.name', 'Beta Oy')
            );
    }

    public function test_it_can_show_only_archived_suppliers()
    {
        Supplier::factory()->create();
        Supplier::factory()->archived()->create(['name' => 'Archived Ltd']);

        $this->get(route('suppliers.index', ['archived' => 1]))
            ->assertInertia(fn ($page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.name', 'Archived Ltd')
            );
    }

    public function test_search_matches_name_supplier_number_business_id_and_vat_number()
    {
        Supplier::factory()->create(['name' => 'Nordic Steel Oy', 'supplier_number' => 'S-100', 'business_id' => '0112038-9', 'vat_number' => 'FI01120389']);
        Supplier::factory()->create(['name' => 'Other Company']);

        foreach (['steel', 'S-100', '0112038', 'fi0112'] as $term) {
            $this->get(route('suppliers.index', ['search' => $term]))
                ->assertInertia(fn ($page) => $page
                    ->has('suppliers.data', 1)
                    ->where('suppliers.data.0.name', 'Nordic Steel Oy')
                );
        }
    }

    public function test_search_treats_percent_and_underscore_as_plain_text()
    {
        Supplier::factory()->create(['name' => '100% Clean Oy']);
        Supplier::factory()->create(['name' => '1000 Clean Oy']);

        $this->get(route('suppliers.index', ['search' => '100%']))
            ->assertInertia(fn ($page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.name', '100% Clean Oy')
            );
    }

    public function test_it_filters_by_status_and_category()
    {
        $packaging = Category::factory()->create(['name' => 'Packaging']);
        Supplier::factory()->create(['name' => 'Active packager', 'status' => SupplierStatus::Active])->categories()->attach($packaging);
        Supplier::factory()->create(['name' => 'Blocked packager', 'status' => SupplierStatus::Blocked])->categories()->attach($packaging);
        Supplier::factory()->create(['name' => 'Active other', 'status' => SupplierStatus::Active]);

        $this->get(route('suppliers.index', ['status' => 'active', 'category' => $packaging->id]))
            ->assertInertia(fn ($page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.name', 'Active packager')
                ->where('suppliers.data.0.categories', ['Packaging'])
            );
    }

    public function test_unknown_filter_values_are_ignored()
    {
        Supplier::factory()->count(2)->create();

        $this->get(route('suppliers.index', ['status' => 'nonsense', 'category' => 'abc']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('suppliers.data', 2));
    }

    public function test_the_list_can_be_sorted_by_each_sortable_column_in_both_directions()
    {
        Supplier::factory()->create(['name' => 'Beta', 'supplier_number' => 'S-2', 'city' => 'Oulu', 'latest_rating_score' => 3.5, 'status' => SupplierStatus::Active]);
        Supplier::factory()->create(['name' => 'Alpha', 'supplier_number' => 'S-3', 'city' => 'Helsinki', 'latest_rating_score' => 4.5, 'status' => SupplierStatus::Blocked]);
        Supplier::factory()->create(['name' => 'Gamma', 'supplier_number' => 'S-1', 'city' => 'Tampere', 'latest_rating_score' => 1.5, 'status' => SupplierStatus::Inactive]);

        $expected = [
            'name' => ['Alpha', 'Beta', 'Gamma'],
            'supplier_number' => ['Gamma', 'Beta', 'Alpha'],
            'location' => ['Alpha', 'Beta', 'Gamma'],
            'latest_rating_score' => ['Gamma', 'Beta', 'Alpha'],
            'status' => ['Beta', 'Alpha', 'Gamma'],
        ];

        foreach ($expected as $column => $ascending) {
            $this->get(route('suppliers.index', ['sort' => $column, 'direction' => 'asc']))
                ->assertInertia(fn ($page) => $page
                    ->where('suppliers.data', fn ($data) => $data->pluck('name')->all() === $ascending)
                    ->where('filters.sort', ['column' => $column, 'direction' => 'asc']));

            $this->get(route('suppliers.index', ['sort' => $column, 'direction' => 'desc']))
                ->assertInertia(fn ($page) => $page
                    ->where('suppliers.data', fn ($data) => $data->pluck('name')->all() === array_reverse($ascending))
                    ->where('filters.sort', ['column' => $column, 'direction' => 'desc']));
        }
    }

    public function test_location_sorts_by_city_then_country_and_a_country_alone_still_counts()
    {
        Supplier::factory()->create(['name' => 'Oulu Sweden', 'city' => 'Oulu', 'country_code' => 'SE']);
        Supplier::factory()->create(['name' => 'Country only', 'city' => '', 'country_code' => 'DE']);
        Supplier::factory()->create(['name' => 'Oulu Finland', 'city' => 'Oulu', 'country_code' => 'FI']);
        Supplier::factory()->create(['name' => 'Nowhere', 'city' => null, 'country_code' => 'ZA']);

        $this->get(route('suppliers.index', ['sort' => 'location', 'direction' => 'asc']))
            ->assertInertia(fn ($page) => $page
                ->where('suppliers.data', fn ($data) => $data->pluck('name')->all() === ['Country only', 'Oulu Finland', 'Oulu Sweden', 'Nowhere']));
    }

    public function test_suppliers_without_a_value_come_last_whichever_way_the_list_is_sorted()
    {
        Supplier::factory()->create(['name' => 'Rated low', 'latest_rating_score' => 1]);
        Supplier::factory()->create(['name' => 'Unrated', 'latest_rating_score' => null]);
        Supplier::factory()->create(['name' => 'Rated high', 'latest_rating_score' => 5]);

        foreach (['asc' => ['Rated low', 'Rated high', 'Unrated'], 'desc' => ['Rated high', 'Rated low', 'Unrated']] as $direction => $names) {
            $this->get(route('suppliers.index', ['sort' => 'latest_rating_score', 'direction' => $direction]))
                ->assertInertia(fn ($page) => $page
                    ->where('suppliers.data', fn ($data) => $data->pluck('name')->all() === $names));
        }
    }

    public function test_an_unknown_sort_column_or_direction_means_the_default_order()
    {
        Supplier::factory()->create(['name' => 'Beta']);
        Supplier::factory()->create(['name' => 'Alpha']);

        foreach ([
            ['sort' => 'risk_level', 'direction' => 'desc'],
            ['sort' => 'name; drop table suppliers', 'direction' => 'asc'],
            ['sort' => 'name', 'direction' => 'sideways'],
            ['sort' => ['name'], 'direction' => ['desc']],
        ] as $query) {
            $this->get(route('suppliers.index', $query))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('suppliers.data.0.name', 'Alpha')
                    ->where('filters.sort', ['column' => 'name', 'direction' => 'asc']));
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_suppliers()
    {
        $categories = Category::factory()->count(3)->create();
        Supplier::factory()->count(25)->create()->each(fn (Supplier $supplier) => $supplier->categories()->attach($categories));

        foreach ([[], ['sort' => 'latest_rating_score', 'direction' => 'desc']] as $query) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('suppliers.index', $query))->assertOk();

            // 7 for the list (one of them the person's hidden columns), plus 4 to open the company: find
            // it, check the membership, set the database's company and remember it as the last one used.
            // Plus 3 for the menu: the person's companies, their open invitations and their unread
            // project notifications.
            $this->assertLessThanOrEqual(7 + 4 + 3, count(DB::getQueryLog()));
        }
    }
}
