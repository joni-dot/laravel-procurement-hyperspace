<?php

namespace Tests\Feature\Srm\Suppliers;

use App\Models\User;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierEditForm;
use App\Modules\Srm\Suppliers\SupplierRecordChecks;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A supplier form opened before someone else saved (another person, another tab, or the same form brought back
 * with Back) must not write its old values over the newer ones.
 */
class OutdatedSupplierFormTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $admin;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->buyer()->create();
        $this->admin = User::factory()->admin()->create();
        $this->supplier = Supplier::factory()->create([
            'name' => 'Nordic Steel', 'country_code' => 'DE', 'phone' => '+49 1', 'payment_terms' => '14 days',
        ]);
    }

    public function test_a_save_from_a_form_opened_before_another_save_is_refused_and_changes_nothing()
    {
        $buyersForm = $this->openForm($this->buyer);
        $adminsForm = $this->openForm($this->admin);

        $this->actingAs($this->buyer)
            ->put(route('suppliers.update', $this->supplier), [...$buyersForm, 'phone' => '+49 2'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->put(route('suppliers.update', $this->supplier), [...$adminsForm, 'payment_terms' => '30 days'])
            ->assertSessionHasErrors(['form_version' => __('This supplier has changed since this form was opened. Reload the page to see the latest version, then make your changes again.')]);

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 2', 'payment_terms' => '14 days']);
    }

    public function test_saving_the_same_form_twice_is_refused_the_second_time()
    {
        // The Back button brings the form back as it was before the first save.
        $form = $this->openForm($this->buyer);
        $this->put(route('suppliers.update', $this->supplier), [...$form, 'payment_terms' => '30 days'])->assertSessionHasNoErrors();

        $this->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 3'])
            ->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 1', 'payment_terms' => '30 days']);
    }

    public function test_a_save_from_a_freshly_opened_form_goes_through_after_another_save()
    {
        $this->actingAs($this->buyer)
            ->put(route('suppliers.update', $this->supplier), [...$this->openForm($this->buyer), 'phone' => '+49 2'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->put(route('suppliers.update', $this->supplier), [...$this->openForm($this->admin), 'payment_terms' => '30 days'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 2', 'payment_terms' => '30 days']);
    }

    public function test_a_change_the_form_does_not_show_does_not_block_a_save()
    {
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['risk_override' => 'high', 'risk_override_reason' => 'Audit found problems'])->save();

        $this->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 2'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 2']);
    }

    public function test_an_outdated_form_is_told_so_rather_than_about_a_field_error()
    {
        $form = $this->openForm($this->buyer);
        $this->actingAs($this->admin)
            ->put(route('suppliers.update', $this->supplier), [...$this->openForm($this->admin), 'phone' => '+49 2'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->buyer)
            ->put(route('suppliers.update', $this->supplier), [...$form, 'email' => 'not an address'])
            ->assertSessionHasErrors('form_version');

        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
    }

    public function test_a_form_of_a_supplier_archived_meanwhile_is_told_so_and_saves_nothing()
    {
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 2', 'email' => 'not an address'])
            ->assertSessionHasErrors(['form_version' => __('This supplier was archived after this form was opened, so the changes were not saved. Reload the page to see it.')]);

        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 1']);
    }

    public function test_the_refused_save_of_a_supplier_archived_meanwhile_stays_on_the_form()
    {
        // The form keeps what was typed only if the refused save comes back to the same page (README "Forms").
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->from(route('suppliers.edit', $this->supplier))
            ->followingRedirects()
            ->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 2'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('srm/suppliers/Edit')
                ->where('errors.form_version', __('This supplier was archived after this form was opened, so the changes were not saved. Reload the page to see it.')));
    }

    public function test_reloading_the_form_of_an_archived_supplier_leads_to_its_page()
    {
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->get(route('suppliers.edit', $this->supplier))
            ->assertRedirect(route('suppliers.show', $this->supplier))
            ->assertInertiaFlash('toast.message', __('This supplier is archived. Restore it to make changes.'));
    }

    public function test_people_who_may_not_edit_suppliers_are_still_refused_for_an_archived_one()
    {
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get(route('suppliers.edit', $this->supplier))->assertForbidden();
        $this->actingAs($viewer)->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 2'])->assertForbidden();

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 1']);
    }

    public function test_a_save_without_the_form_version_is_refused()
    {
        $form = $this->openForm($this->buyer);
        unset($form['form_version']);

        $this->put(route('suppliers.update', $this->supplier), [...$form, 'phone' => '+49 2'])
            ->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('suppliers', ['id' => $this->supplier->id, 'phone' => '+49 1']);
    }

    public function test_the_version_covers_every_field_the_form_saves()
    {
        // A field missing from the version could be changed by someone else without stopping an older form.
        $saved = array_values(array_filter(
            array_keys(SupplierRecordChecks::rules($this->supplier->id, 'FI')),
            fn (string $field) => ! str_contains($field, '.'),
        ));

        $this->assertEqualsCanonicalizing($saved, array_keys(SupplierEditForm::values($this->supplier)));
    }

    /**
     * What the edit page sends back when saved unchanged: its fields and its version.
     *
     * @return array<string, mixed>
     */
    private function openForm(User $user): array
    {
        $form = [];

        $this->actingAs($user)
            ->get(route('suppliers.edit', $this->supplier))
            ->assertInertia(function (AssertableInertia $page) use (&$form) {
                $form = [...$page->toArray()['props']['supplier'], 'form_version' => $page->toArray()['props']['formVersion']];
            });

        unset($form['id']);

        return array_map(fn (mixed $value) => $value ?? '', $form);
    }
}
