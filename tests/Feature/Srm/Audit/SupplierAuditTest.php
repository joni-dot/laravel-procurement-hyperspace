<?php

namespace Tests\Feature\Srm\Audit;

use App\Models\User;
use App\Modules\Srm\Actions\Ratings\RecalculateOverallScores;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * What the audit log keeps of a supplier (README "Audit log"): its fields old and new, its categories with the
 * same save, never its email, phone, notes or risk reason, and nothing of its calculated columns.
 */
class SupplierAuditTest extends TestCase
{
    use ReadsAuditEntries, SendsFormVersions;
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->buyer()->create();
        $this->actingAs($this->buyer);
    }

    public function test_creating_a_supplier_records_its_fields_and_categories_in_one_entry()
    {
        $categories = $this->withoutAudit(fn () => [Category::factory()->create(['name' => 'Steel']), Category::factory()->create(['name' => 'Paint'])]);

        $this->post(route('suppliers.store'), [
            ...$this->validInput(),
            'responsible_user_id' => $this->buyer->id,
            'category_ids' => [$categories[0]->id, $categories[1]->id],
        ])->assertSessionHasNoErrors();

        $supplier = Supplier::sole();
        $entry = $this->entriesOf('srm.supplier')->sole();

        $this->assertSame(['created', 'user', $this->buyer->id, $supplier->id, 'Nordic Steel Oy', $supplier->id], [
            $entry->event, $entry->actor_type, $entry->actor_user_id, $entry->subject_id, $entry->subject_label, $entry->getAttribute('supplier_id'),
        ]);
        $this->assertSame([null, 'Nordic Steel Oy'], $entry->changes['name']);
        $this->assertSame([null, 'active'], $entry->changes['status']);
        $this->assertSame([null, $this->buyer->id], $entry->changes['responsible_user_id']);
        $this->assertSame([null, ['Paint', 'Steel']], $entry->changes['categories']);
        $this->assertNull($entry->changes['email']);
        $this->assertNull($entry->changes['phone']);
        $this->assertNull($entry->changes['notes']);
        $this->assertNull($entry->getAttribute('contract_id'));
        $this->assertNotKept('sales@nordicsteel.fi');
        $this->assertNotKept('123 4567');
        $this->assertNotKept('Reliable');
    }

    public function test_an_update_records_only_what_changed_with_the_categories_in_the_same_entry()
    {
        [$supplier, $steel, $paint] = $this->withoutAudit(function () {
            $supplier = Supplier::factory()->create($this->savedAsTheFormDoes());
            $steel = Category::factory()->create(['name' => 'Steel']);
            $supplier->categories()->attach($steel);

            return [$supplier, $steel, Category::factory()->create(['name' => 'Paint'])];
        });

        $this->put(route('suppliers.update', $supplier), [...$this->supplierFormVersion($supplier),
            ...$this->validInput(),
            'city' => 'Espoo',
            'notes' => 'Changed their mind.',
            'category_ids' => [$steel->id, $paint->id],
        ])->assertSessionHasNoErrors();

        $entry = $this->entriesOf('srm.supplier')->sole();
        $this->assertSame('updated', $entry->event);
        $this->assertSame([
            'categories' => [['Steel'], ['Paint', 'Steel']],
            // The address is where someone may live (a sole trader): recorded only as changed.
            'city' => null,
            'notes' => null,
        ], collect($entry->changes)->sortKeys()->all());
        $this->assertNotKept('Changed their mind');
        $this->assertNotKept('Espoo');
    }

    public function test_saving_the_form_unchanged_records_nothing_and_categories_alone_get_an_entry()
    {
        [$supplier, $steel] = $this->withoutAudit(function () {
            $supplier = Supplier::factory()->create($this->savedAsTheFormDoes());

            return [$supplier, Category::factory()->create(['name' => 'Steel'])];
        });

        $this->put(route('suppliers.update', $supplier), [...$this->supplierFormVersion($supplier), ...$this->validInput()])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->entriesOf('srm.supplier'));

        $this->put(route('suppliers.update', $supplier), [...$this->supplierFormVersion($supplier), ...$this->validInput(), 'category_ids' => [$steel->id]])->assertSessionHasNoErrors();
        $this->assertSame(['categories' => [null, ['Steel']]], $this->entriesOf('srm.supplier')->sole()->changes);
    }

    public function test_archiving_and_restoring_are_events_of_their_own()
    {
        $supplier = $this->withoutAudit(fn () => Supplier::factory()->create());

        $this->post(route('suppliers.archive', $supplier))->assertRedirect();
        $this->post(route('suppliers.restore', $supplier))->assertRedirect();

        $this->assertSame(['archived', 'restored'], $this->entriesOf('srm.supplier')->pluck('event')->all());
    }

    public function test_a_risk_level_set_by_hand_keeps_the_level_but_never_the_reason()
    {
        $supplier = $this->withoutAudit(fn () => Supplier::factory()->create());

        $this->put(route('suppliers.risk.update', $supplier), ['level' => 'high', 'reason' => 'Rumours of bankruptcy'])->assertSessionHasNoErrors();
        $this->delete(route('suppliers.risk.destroy', $supplier))->assertRedirect();

        $entries = $this->entriesOf('srm.supplier');
        $this->assertSame(['risk_override' => [null, 'high'], 'risk_override_reason' => null], $entries[0]->changes);
        $this->assertSame(['risk_override' => ['high', null], 'risk_override_reason' => null], $entries[1]->changes);
        $this->assertNotKept('bankruptcy');
    }

    public function test_calculated_scores_record_nothing()
    {
        $supplier = $this->withoutAudit(function () {
            $supplier = Supplier::factory()->create();
            SupplierRating::factory()->create(['supplier_id' => $supplier->id, 'overall_score' => '2.00']);

            return $supplier;
        });

        app(RecalculateOverallScores::class)->handle();
        $supplier->refresh()->refreshLatestRatingScore();

        $this->assertNotNull($supplier->latest_rating_score);
        $this->assertCount(0, $this->entriesOf('srm.supplier'));
        $this->assertCount(0, $this->entriesOf('srm.supplier_rating'));
    }

    public function test_deleting_a_category_records_it_on_each_supplier_that_had_it()
    {
        $admin = User::factory()->admin()->create();
        [$steel, $first, $archived, $other] = $this->withoutAudit(function () {
            $steel = Category::factory()->create(['name' => 'Steel']);
            $paint = Category::factory()->create(['name' => 'Paint']);
            $first = Supplier::factory()->create(['name' => 'First Oy']);
            $first->categories()->attach([$steel->id, $paint->id]);
            $archived = Supplier::factory()->create(['name' => 'Archived Oy', 'archived_at' => now()]);
            $archived->categories()->attach($steel);
            $other = Supplier::factory()->create(['name' => 'Other Oy']);
            $other->categories()->attach($paint);

            return [$steel, $first, $archived, $other];
        });

        $this->actingAs($admin)->delete(route('admin.categories.destroy', $steel))->assertRedirect();

        $entries = $this->entriesOf('srm.supplier')->keyBy('subject_id');
        $this->assertSame([$first->id, $archived->id], $entries->keys()->sort()->values()->all());
        $this->assertSame(['categories' => [['Paint', 'Steel'], ['Paint']]], $entries[$first->id]->changes);
        $this->assertSame(['categories' => [['Steel'], null]], $entries[$archived->id]->changes);
        $this->assertSame(['deleted', 'Steel'], [$this->entriesOf('srm.category')->sole()->event, $this->entriesOf('srm.category')->sole()->subject_label]);
        $this->assertFalse($entries->has($other->id));
    }

    /**
     * The form's input as saved: the fields it leaves out are empty.
     *
     * @return array<string, string|null>
     */
    private function savedAsTheFormDoes(): array
    {
        $empty = array_fill_keys(['supplier_number', 'responsible_user_id', 'business_id', 'vat_number', 'street_address', 'postal_code',
            'website', 'payment_terms', 'currency_code', 'delivery_term', 'delivery_place'], null);

        return [...$empty, ...$this->validInput()];
    }

    /**
     * @return array<string, string>
     */
    private function validInput(): array
    {
        return [
            'name' => 'Nordic Steel Oy',
            'status' => 'active',
            'country_code' => 'FI',
            'city' => 'Helsinki',
            'email' => 'sales@nordicsteel.fi',
            'phone' => '+358 9 123 4567',
            'notes' => 'Reliable.',
        ];
    }
}
