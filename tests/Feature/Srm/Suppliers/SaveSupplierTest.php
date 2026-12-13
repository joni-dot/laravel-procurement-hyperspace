<?php

namespace Tests\Feature\Srm\Suppliers;

use App\Audit\AuditEntry;
use App\Modules\Srm\Actions\Suppliers\SaveSupplier;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Eloquent\Collection;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The one way the supplier form and the API save a supplier with its categories, so both are recorded alike.
 */
class SaveSupplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_supplier_is_saved_with_its_categories_in_one_audit_entry()
    {
        [$steel, $wood] = [Category::factory()->create(['name' => 'Steel']), Category::factory()->create(['name' => 'Wood'])];

        $supplier = app(SaveSupplier::class)->handle(new Supplier(['name' => 'Example Fasteners Ltd', 'country_code' => 'FI', 'status' => 'active']), new Collection([$wood, $steel]));

        $this->assertEqualsCanonicalizing([$steel->id, $wood->id], $supplier->categories()->pluck('categories.id')->all());
        $entry = AuditEntry::query()->where('subject_type', 'srm.supplier')->where('subject_id', $supplier->id)->sole();
        $this->assertSame('created', $entry->event);
        $this->assertEqualsCanonicalizing(['Steel', 'Wood'], $entry->changes['categories'][1]);
    }

    public function test_without_category_ids_the_categories_stay_as_they_are()
    {
        $supplier = Supplier::factory()->create(['name' => 'Old name']);
        $category = Category::factory()->create();
        $supplier->categories()->attach($category);

        app(SaveSupplier::class)->handle($supplier->fill(['name' => 'New name']), null);

        $this->assertSame([$category->id], $supplier->categories()->pluck('categories.id')->all());
        $this->assertArrayNotHasKey('categories', AuditEntry::query()->where('subject_id', $supplier->id)->latest('id')->firstOrFail()->changes);
    }

    public function test_an_empty_list_takes_every_category_away()
    {
        $supplier = Supplier::factory()->create();
        $supplier->categories()->attach(Category::factory()->create(['name' => 'Steel']));

        app(SaveSupplier::class)->handle($supplier, new Collection);

        $this->assertSame(0, $supplier->categories()->count());
        $this->assertSame([['Steel'], null], AuditEntry::query()->where('subject_id', $supplier->id)->latest('id')->firstOrFail()->changes['categories']);
    }
}
