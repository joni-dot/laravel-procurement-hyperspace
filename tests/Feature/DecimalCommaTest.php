<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Supplier;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * Money and quantities may be typed with a decimal comma, as in Finnish and most of Europe, or a dot.
 * Separators between thousands are refused rather than guessed.
 */
class DecimalCommaTest extends TestCase
{
    use RefreshDatabase, SendsFormVersions;

    private const string AMBIGUOUS_MESSAGE = 'Is this a thousand or a number with three decimals? Type thousands without a separator, e.g. 1000.';

    private const string THOUSANDS_MESSAGE = 'Type the number without separators between thousands, e.g. 1234,56.';

    private const string DECIMALS_MESSAGE = 'Use at most :decimals decimals.';

    private const string NOT_A_NUMBER_MESSAGE = 'Type a number, e.g. 1234,56.';

    public function test_spend_takes_a_decimal_comma_or_dot_and_refuses_thousands_separators()
    {
        $supplier = Supplier::factory()->create();
        $this->actingAs(User::factory()->buyer()->create());
        $store = route('suppliers.spend.store', $supplier);

        $this->post($store, ['year' => 2025, 'amount' => '1234,56', 'currency_code' => 'EUR'])->assertSessionHasNoErrors();
        $this->post($store, ['year' => 2024, 'amount' => '99.5', 'currency_code' => 'EUR'])->assertSessionHasNoErrors();

        // The message says what is wrong with the number as typed.
        $wrongNumbers = [
            '1 234,56' => __(self::THOUSANDS_MESSAGE),
            '1.234,56' => __(self::THOUSANDS_MESSAGE),
            '1,234.56' => __(self::THOUSANDS_MESSAGE),
            '1,000' => __(self::THOUSANDS_MESSAGE),
            '12.3456' => __(self::DECIMALS_MESSAGE, ['decimals' => 2]),
            '0,001' => __(self::DECIMALS_MESSAGE, ['decimals' => 2]),
            'abc' => __(self::NOT_A_NUMBER_MESSAGE),
            '€100' => __(self::NOT_A_NUMBER_MESSAGE),
            '1e5' => __(self::NOT_A_NUMBER_MESSAGE),
            '12,' => __(self::NOT_A_NUMBER_MESSAGE),
        ];

        foreach ($wrongNumbers as $typed => $message) {
            $this->post($store, ['year' => 2023, 'amount' => (string) $typed, 'currency_code' => 'EUR'])
                ->assertSessionHasErrors(['amount' => $message]);
        }

        $this->assertDatabaseHas('supplier_spends', ['supplier_id' => $supplier->id, 'year' => 2025, 'amount' => '1234.56']);
        $this->assertDatabaseHas('supplier_spends', ['supplier_id' => $supplier->id, 'year' => 2024, 'amount' => '99.50']);
        $this->assertDatabaseMissing('supplier_spends', ['supplier_id' => $supplier->id, 'year' => 2023]);
    }

    public function test_a_contract_value_takes_a_decimal_comma()
    {
        $supplier = Supplier::factory()->create();
        $this->actingAs(User::factory()->buyer()->create());
        $contract = [
            'title' => 'Steel supply',
            'contract_type_id' => ContractType::query()->value('id'),
            'status' => 'active',
            'starts_on' => '2026-01-01',
            'currency_code' => 'EUR',
            'value_period' => 'total',
        ];

        $this->post(route('suppliers.contracts.store', $supplier), [...$contract, 'value' => '25000,5'])->assertSessionHasNoErrors();
        $this->post(route('suppliers.contracts.store', $supplier), [...$contract, 'title' => 'Other', 'value' => '25.000,50'])
            ->assertSessionHasErrors(['value' => __(self::THOUSANDS_MESSAGE)]);

        $this->assertDatabaseHas('contracts', ['supplier_id' => $supplier->id, 'title' => 'Steel supply', 'value' => '25000.50']);
    }

    public function test_a_package_quantity_takes_a_decimal_comma()
    {
        $manager = User::factory()->create();
        $project = Project::factory()->withMember($manager, ProjectRole::ProjectManager)->create();
        $category = ProjectCategory::factory()->for($project)->create();
        $package = app(CreatePackage::class)->handle($project->fresh(), 'Cable', $category);
        $formVersion = '';
        $this->actingAs($manager)->get(route('projects.packages.edit', [$project, $package]))
            ->assertInertia(function (AssertableInertia $page) use (&$formVersion) {
                $formVersion = $page->toArray()['props']['formVersion'];
            });

        $this->put(route('projects.packages.update', [$project, $package]), [
            'title' => 'Cable', 'category_id' => $category->id, 'status' => 'draft', 'quantity' => '12,5', 'unit' => 'km', 'form_version' => $formVersion,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('packages', ['id' => $package->id, 'quantity' => '12.500']);

        $wrongNumbers = [
            '0.1234' => __(self::DECIMALS_MESSAGE, ['decimals' => 3]),
            'abc' => __(self::NOT_A_NUMBER_MESSAGE),
            '1e3' => __(self::NOT_A_NUMBER_MESSAGE),
            '12.5kg' => __(self::NOT_A_NUMBER_MESSAGE),
            '1 234,5' => __(self::THOUSANDS_MESSAGE),
        ];

        foreach ($wrongNumbers as $typed => $message) {
            $this->put(route('projects.packages.update', [$project, $package]), [
                ...$this->packageFormVersion($package), 'title' => 'Cable', 'category_id' => $category->id, 'status' => 'draft', 'quantity' => (string) $typed,
            ])->assertSessionHasErrors(['quantity' => $message]);
        }
    }

    public function test_a_package_quantity_that_could_be_a_thousand_is_refused_unless_it_is_the_saved_one()
    {
        $manager = User::factory()->create();
        $project = Project::factory()->withMember($manager, ProjectRole::ProjectManager)->create();
        $category = ProjectCategory::factory()->for($project)->create();
        $package = app(CreatePackage::class)->handle($project->fresh(), 'Cable', $category);
        $package->forceFill(['quantity' => '1.125'])->save();
        $this->actingAs($manager);
        $save = fn (string $quantity) => $this->put(route('projects.packages.update', [$project, $package]), [
            ...$this->packageFormVersion($package), 'title' => 'Cable', 'category_id' => $category->id, 'status' => 'draft', 'quantity' => $quantity,
        ]);

        // One thousand, or one with three decimals? Asked rather than guessed.
        foreach (['1,000', '1.500', '12,250'] as $typed) {
            $save($typed)->assertSessionHasErrors(['quantity' => __(self::AMBIGUOUS_MESSAGE)]);
        }
        // Either reading of a negative one is refused, so it is told that instead of being asked.
        $save('-1,000')->assertSessionHasErrors(['quantity' => __('Enter a quantity above 0, at most :max.', ['max' => '99,999,999,999'])]);

        $this->assertDatabaseHas('packages', ['id' => $package->id, 'quantity' => '1.125']);

        // The saved quantity, as the edit form shows it, saves unchanged; numbers that can't be thousands go through.
        foreach (['1.125', '1,125', '0,125', '1234,567', '2,25', '1000'] as $typed) {
            $save($typed)->assertSessionHasNoErrors();
        }

        $this->assertDatabaseHas('packages', ['id' => $package->id, 'quantity' => '1000.000']);
    }

    public function test_a_whole_number_typed_with_a_decimal_comma_is_refused_not_read_as_another_number()
    {
        $user = User::factory()->create(['notification_days' => 7]);

        $this->actingAs($user)
            ->put(route('notification-days.update'), ['notification_days' => '2,5'])
            ->assertSessionHasErrors('notification_days');

        $this->assertSame(7, $user->fresh()?->notification_days);
    }
}
