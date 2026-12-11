<?php

namespace Tests\Feature\Srm\Contracts;

use App\Forms\FormVersion;
use App\Models\User;
use App\Modules\Srm\Forms\ContractEditForm;
use App\Modules\Srm\Http\Requests\Suppliers\ContractRequest;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A contract form opened before someone else saved (another person, another tab, or the same form brought back
 * with Back) must not write its old values over the newer ones.
 */
class OutdatedContractFormTest extends TestCase
{
    use RefreshDatabase;

    private const string ARCHIVED = 'This supplier was archived after this form was opened, so the changes were not saved. Reload the page to see it.';

    private const string OUTDATED = 'This contract has changed since this form was opened. Reload the page to see the latest version, then make your changes again.';

    private User $buyer;

    private User $admin;

    private Supplier $supplier;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->buyer()->create();
        $this->admin = User::factory()->admin()->create();
        $this->supplier = Supplier::factory()->create();
        $this->contract = Contract::factory()->for($this->supplier)->create([
            'title' => 'Steel framework', 'value' => '1000.00', 'notes' => 'First note',
        ]);
        $this->contract->reminders()->create(['days_before' => 30, 'remind_on' => today()->addDays(335)]);
    }

    public function test_a_save_from_a_form_opened_before_another_save_is_refused_and_changes_nothing()
    {
        $buyersForm = $this->openForm($this->buyer);
        $adminsForm = $this->openForm($this->admin);

        $this->actingAs($this->buyer)
            ->put($this->updateUrl(), [...$buyersForm, 'value' => '2000'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$adminsForm, 'notes' => 'Admin note'])
            ->assertSessionHasErrors(['form_version' => __(self::OUTDATED)]);

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'value' => '2000.00', 'notes' => 'First note']);
    }

    public function test_saving_the_same_form_twice_is_refused_the_second_time()
    {
        // The Back button brings the form back as it was before the first save.
        $form = $this->openForm($this->buyer);
        $this->put($this->updateUrl(), [...$form, 'notes' => 'Second note'])->assertSessionHasNoErrors();

        $this->put($this->updateUrl(), [...$form, 'title' => 'Renamed'])->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'title' => 'Steel framework', 'notes' => 'Second note']);
    }

    public function test_a_changed_reminder_list_makes_an_open_form_outdated()
    {
        // Reminders are saved with the form, so a form that still holds the old list would put it back.
        $form = $this->openForm($this->buyer);
        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$this->openForm($this->admin), 'reminder_days' => [30, 7]])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->buyer)
            ->put($this->updateUrl(), [...$form, 'notes' => 'Buyer note'])
            ->assertSessionHasErrors('form_version');

        $this->assertEqualsCanonicalizing([30, 7], $this->contract->reminders()->pluck('days_before')->all());
    }

    public function test_a_save_from_a_freshly_opened_form_goes_through_after_another_save()
    {
        $this->actingAs($this->buyer)
            ->put($this->updateUrl(), [...$this->openForm($this->buyer), 'value' => '2000'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$this->openForm($this->admin), 'notes' => 'Admin note'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'value' => '2000.00', 'notes' => 'Admin note']);
    }

    public function test_a_change_the_form_does_not_show_does_not_block_a_save()
    {
        $this->contract->forceFill(['owner_user_id' => $this->buyer->id])->save();
        $form = $this->openForm($this->buyer);
        $this->contract->reminders()->update(['sent_at' => now()]);
        $this->buyer->forceFill(['name' => 'Renamed Buyer'])->save();

        $this->put($this->updateUrl(), [...$form, 'notes' => 'Buyer note'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'notes' => 'Buyer note']);
    }

    public function test_an_outdated_form_is_told_so_rather_than_about_a_field_error()
    {
        $form = $this->openForm($this->buyer);
        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$this->openForm($this->admin), 'notes' => 'Admin note'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->buyer)
            ->put($this->updateUrl(), [...$form, 'value' => 'not a number'])
            ->assertSessionHasErrors('form_version');

        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
    }

    public function test_a_form_of_a_contract_whose_supplier_was_archived_meanwhile_is_told_so_and_saves_nothing()
    {
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$form, 'notes' => 'Admin note', 'value' => 'not a number'])
            ->assertSessionHasErrors(['form_version' => __(self::ARCHIVED)]);

        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'notes' => 'First note']);
    }

    public function test_the_refused_save_of_a_contract_whose_supplier_was_archived_meanwhile_stays_on_the_form()
    {
        // The form keeps what was typed only if the refused save comes back to the same page (README "Forms").
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->from(route('suppliers.contracts.edit', [$this->supplier, $this->contract]))
            ->followingRedirects()
            ->put($this->updateUrl(), [...$form, 'notes' => 'Buyer note'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('srm/suppliers/contracts/Edit')
                ->where('errors.form_version', __(self::ARCHIVED)));
    }

    public function test_reloading_the_contract_form_of_an_archived_supplier_leads_to_the_supplier()
    {
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->get(route('suppliers.contracts.edit', [$this->supplier, $this->contract]))
            ->assertRedirect(route('suppliers.show', $this->supplier))
            ->assertInertiaFlash('toast.message', __('This supplier is archived. Restore it to make changes.'));
    }

    public function test_people_who_may_not_edit_contracts_are_still_refused_for_an_archived_supplier()
    {
        $form = $this->openForm($this->buyer);
        $this->supplier->forceFill(['archived_at' => now()])->save();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get(route('suppliers.contracts.edit', [$this->supplier, $this->contract]))->assertForbidden();
        $this->actingAs($viewer)->put($this->updateUrl(), [...$form, 'notes' => 'Viewer note'])->assertForbidden();

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'notes' => 'First note']);
    }

    public function test_a_new_contract_for_an_archived_supplier_is_still_refused()
    {
        $this->supplier->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->buyer)
            ->post(route('suppliers.contracts.store', $this->supplier), ['title' => 'Late contract'])
            ->assertForbidden();

        $this->assertDatabaseMissing('contracts', ['title' => 'Late contract']);
    }

    public function test_a_save_without_the_form_version_is_refused()
    {
        $form = $this->openForm($this->buyer);
        unset($form['form_version']);

        $this->put($this->updateUrl(), [...$form, 'notes' => 'Buyer note'])
            ->assertSessionHasErrors(['form_version' => __(self::OUTDATED)]);

        $this->assertDatabaseHas('contracts', ['id' => $this->contract->id, 'notes' => 'First note']);
    }

    public function test_a_new_contract_needs_no_form_version()
    {
        $form = $this->openForm($this->buyer);
        unset($form['form_version'], $form['contract_number']);

        $this->post(route('suppliers.contracts.store', $this->supplier), [...$form, 'title' => 'Second contract'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('contracts', ['supplier_id' => $this->supplier->id, 'title' => 'Second contract']);
    }

    public function test_the_version_covers_every_field_the_form_saves()
    {
        // A field missing from the version could be changed by someone else without stopping an older form.
        $saved = array_values(array_filter(
            array_keys((new ContractRequest)->rules()),
            fn (string $field) => ! str_contains($field, '.') && $field !== FormVersion::FIELD,
        ));

        $this->assertEqualsCanonicalizing($saved, array_keys(ContractEditForm::values($this->contract)));
    }

    private function updateUrl(): string
    {
        return route('suppliers.contracts.update', [$this->supplier, $this->contract]);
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
            ->get(route('suppliers.contracts.edit', [$this->supplier, $this->contract]))
            ->assertInertia(function (AssertableInertia $page) use (&$form) {
                $form = [...$page->toArray()['props']['contract'], 'form_version' => $page->toArray()['props']['formVersion']];
            });

        unset($form['id']);

        return array_map(fn (mixed $value) => $value ?? '', $form);
    }
}
