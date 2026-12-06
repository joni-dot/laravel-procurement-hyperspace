<?php

namespace Tests\Feature\Srm\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Models\User;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Supplier;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A contact is a person: the log says that their details changed, never what they are, and shows their name only
 * while the contact exists (README "Audit log").
 */
class ContactAuditTest extends TestCase
{
    use ReadsAuditEntries;
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = $this->withoutAudit(fn () => Supplier::factory()->create());
        $this->actingAs(User::factory()->buyer()->create());
    }

    public function test_a_contacts_details_are_never_kept_only_that_they_changed()
    {
        $this->post(route('suppliers.contacts.store', $this->supplier), [
            'name' => 'Maija Meikäläinen',
            'job_title' => 'Sales manager',
            'email' => 'maija@example.com',
            'phone' => '+358 40 123 4567',
            'is_primary' => '1',
        ])->assertSessionHasNoErrors();
        $contact = Contact::sole();

        $this->put(route('suppliers.contacts.update', [$this->supplier, $contact]), [
            'name' => 'Maija Virtanen',
            'job_title' => 'Sales manager',
            'email' => 'maija.virtanen@example.com',
            'phone' => '+358 40 123 4567',
            'is_primary' => '1',
        ])->assertSessionHasNoErrors();

        [$created, $updated] = $this->entriesOf('srm.contact')->all();
        // jsonb keeps keys in an order of its own.
        $this->assertEquals(['name' => null, 'job_title' => null, 'email' => null, 'phone' => null, 'is_primary' => [null, true]], $created->changes);
        $this->assertEquals(['name' => null, 'email' => null], $updated->changes);
        $this->assertSame([$this->supplier->id, null], [$created->getAttribute('supplier_id'), $created->subject_label]);

        foreach (['Maija', 'Meikäläinen', 'Virtanen', 'Sales manager', 'example.com', '123 4567'] as $secret) {
            $this->assertNotKept($secret);
        }
    }

    public function test_the_history_names_a_contact_while_it_exists_and_not_after()
    {
        $contact = $this->withoutAudit(fn () => Contact::factory()->for($this->supplier)->create(['name' => 'Maija Meikäläinen']));
        $contact->update(['job_title' => 'Buyer']);

        $this->assertSame('Maija Meikäläinen', $this->describedNames()[0]);

        $this->delete(route('suppliers.contacts.destroy', [$this->supplier, $contact]))->assertRedirect();

        $this->assertSame(['deleted', null], [$this->entriesOf('srm.contact')->last()?->event, $this->entriesOf('srm.contact')->last()?->subject_label]);
        $this->assertSame([null, null], $this->describedNames());
    }

    public function test_choosing_another_primary_contact_records_the_one_that_stopped_being_primary()
    {
        [$old, $new] = $this->withoutAudit(fn () => [
            Contact::factory()->for($this->supplier)->create(['is_primary' => true]),
            Contact::factory()->for($this->supplier)->create(['is_primary' => false]),
        ]);

        $this->put(route('suppliers.contacts.update', [$this->supplier, $new]), [...$new->only(['name', 'job_title', 'email', 'phone']), 'is_primary' => '1'])
            ->assertSessionHasNoErrors();

        $entries = $this->entriesOf('srm.contact')->keyBy('subject_id');
        $this->assertSame(['is_primary' => [true, false]], $entries[$old->id]->changes);
        $this->assertSame(['is_primary' => [false, true]], $entries[$new->id]->changes);
    }

    /**
     * @return list<string|null>
     */
    private function describedNames(): array
    {
        $entries = AuditEntry::query()->where('subject_type', 'srm.contact')->orderByDesc('id')->get();

        return array_map(fn (array $entry) => $entry['subject']['name'], app(AuditTrail::class)->describe($entries));
    }
}
