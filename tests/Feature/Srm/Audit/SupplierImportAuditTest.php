<?php

namespace Tests\Feature\Srm\Audit;

use App\Audit\AuditEntry;
use App\Models\User;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Supplier;
use Tests\Concerns\RefreshDatabase;
use Tests\Feature\Srm\Suppliers\Import\ImportsSupplierFiles;
use Tests\TestCase;

/**
 * An import inserts suppliers and contacts many rows at a time, without model events, so it records their
 * "created" entries itself, and one entry for the import as a whole (README "Audit log").
 */
class SupplierImportAuditTest extends TestCase
{
    use ImportsSupplierFiles;
    use ReadsAuditEntries;
    use RefreshDatabase;

    public function test_an_import_records_each_supplier_and_contact_and_the_import_itself()
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $this->withoutAudit(fn () => Category::factory()->create(['name' => 'Steel']));

        $this->import($this->csvFile([
            ['Name', 'Country', 'City', 'Email', 'Notes', 'Categories', 'Contact name', 'Contact email'],
            ['Nordic Steel Oy', 'FI', 'Helsinki', 'sales@nordicsteel.fi', 'Reliable.', 'Steel;Logistics', 'Maija Meikäläinen', 'maija@nordicsteel.fi'],
            ['German Parts GmbH', 'DE', '', '', '', '', '', ''],
        ]))->assertSessionHasNoErrors();

        $nordic = Supplier::where('name', 'Nordic Steel Oy')->sole();
        $german = Supplier::where('name', 'German Parts GmbH')->sole();
        $suppliers = $this->entriesOf('srm.supplier')->keyBy('subject_id');

        $this->assertEqualsCanonicalizing([$german->id, $nordic->id], $suppliers->keys()->all());
        $entry = $suppliers[$nordic->id];
        $this->assertSame(['created', 'user', $admin->id, 'Nordic Steel Oy', $nordic->id], [
            $entry->event, $entry->actor_type, $entry->actor_user_id, $entry->subject_label, $entry->getAttribute('supplier_id'),
        ]);
        $this->assertNull($entry->changes['city']);
        $this->assertSame([null, 'FI'], $entry->changes['country_code']);
        $this->assertSame([null, ['Logistics', 'Steel']], $entry->changes['categories']);
        $this->assertNull($entry->changes['email']);
        $this->assertNull($entry->changes['notes']);
        $this->assertArrayNotHasKey('categories', $suppliers[$german->id]->changes);

        $contact = $this->entriesOf('srm.contact')->sole();
        $this->assertSame([Contact::sole()->id, $nordic->id, null], [$contact->subject_id, $contact->getAttribute('supplier_id'), $contact->subject_label]);
        $this->assertEquals(['name' => null, 'email' => null, 'is_primary' => [null, true]], $contact->changes);

        $this->assertSame(['created', 'Logistics'], [$this->entriesOf('srm.category')->sole()->event, $this->entriesOf('srm.category')->sole()->subject_label]);

        $import = $this->entriesOf('srm.import')->sole();
        $this->assertSame(['imported', $admin->id, null, null], [$import->event, $import->actor_user_id, $import->subject_id, $import->getAttribute('supplier_id')]);
        $this->assertEquals(['suppliers' => [null, 2], 'contacts' => [null, 1], 'new_categories' => [null, ['Logistics']]], $import->changes);

        foreach (['sales@nordicsteel', 'Reliable', 'Maija', 'Meikäläinen'] as $secret) {
            $this->assertNotKept($secret);
        }
    }

    public function test_buyers_and_admins_who_may_import_see_imports_and_viewers_do_not()
    {
        $buyer = User::factory()->buyer()->create();
        $this->actingAs($buyer);

        $this->import($this->csvFile([['Name', 'Country'], ['Nordic Steel Oy', 'FI']]))->assertSessionHasNoErrors();

        $this->assertSame(1, AuditEntry::query()->visibleTo($buyer)->where('subject_type', 'srm.import')->count());
        $this->assertSame(1, AuditEntry::query()->visibleTo(User::factory()->admin()->create())->where('subject_type', 'srm.import')->count());
        $this->assertSame(0, AuditEntry::query()->visibleTo(User::factory()->create())->where('subject_type', 'srm.import')->count());
    }
}
