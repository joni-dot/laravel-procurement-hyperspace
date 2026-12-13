<?php

namespace Tests\Feature\Srm;

use App\Models\User;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use Tests\Concerns\AssertsPlainFormMessages;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * Messages of the supplier forms name each field the way the form labels it, in plain words, and whole-number
 * fields accept a leading zero (README "Forms").
 */
class FormMessagesTest extends TestCase
{
    use AssertsPlainFormMessages, RefreshDatabase, SendsFormVersions;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = Supplier::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_contract_messages_name_the_fields_as_the_form_labels_them()
    {
        $store = route('suppliers.contracts.store', $this->supplier);

        $this->assertPlainMessage($this->post($store, $this->contract(['value' => '-5'])), 'value', 'The amount field must be at least 0.');
        $this->assertPlainMessage($this->post($store, $this->contract(['contract_type_id' => ''])), 'contract_type_id', 'The type field is required.');
        $this->assertPlainMessage($this->post($store, $this->contract(['value_period' => ''])), 'value_period', 'The period field is required when amount is present.');
        $this->assertPlainMessage(
            $this->post($store, $this->contract(['owner_user_id' => User::factory()->create()->id])),
            'owner_user_id', 'Choose a contract owner from the list.',
        );
        $this->assertPlainMessage($this->post($store, $this->contract(['title' => str_repeat('x', 256)])), 'title', 'The title field must not be longer than 255 characters.');
    }

    public function test_contract_renewal_and_reminder_messages_say_which_box_is_wrong()
    {
        $store = route('suppliers.contracts.store', $this->supplier);
        $renewing = ['auto_renews' => '1', 'ends_on' => '2027-12-31', 'renewal_term_months' => '12', 'notice_period_days' => '90'];

        $this->assertPlainMessage($this->post($store, $this->contract([...$renewing, 'renewal_term_months' => '2,5'])), 'renewal_term_months', 'Renews for (months) must be a whole number from 1 to 120.');
        $this->assertPlainMessage($this->post($store, $this->contract([...$renewing, 'renewal_term_months' => ''])), 'renewal_term_months', 'Type how many months the contract renews for.');
        $this->assertPlainMessage($this->post($store, $this->contract([...$renewing, 'ends_on' => ''])), 'ends_on', 'A contract that renews automatically needs an end date.');
        $this->assertPlainMessage($this->post($store, $this->contract([...$renewing, 'notice_period_days' => '9,0'])), 'notice_period_days', 'Notice period (days) must be a whole number from 0 to 730.');
        $this->assertPlainMessage(
            $this->post($store, $this->contract(['ends_on' => '2027-12-31', 'reminder_days' => ['30', '2,5']])),
            'reminder_days.1', 'Reminder 2 must be a whole number of days from 1 to 365.',
        );
        $this->assertPlainMessage(
            $this->post($store, $this->contract(['ends_on' => '2027-12-31', 'reminder_days' => ['30', '14', '30']])),
            'reminder_days.2', 'Reminder 3 has the same number of days as another reminder.',
        );

        $this->assertSame(0, Contract::count());
    }

    public function test_contract_whole_numbers_accept_a_leading_zero()
    {
        $this->post(route('suppliers.contracts.store', $this->supplier), $this->contract([
            'auto_renews' => '1', 'ends_on' => '2027-12-31', 'renewal_term_months' => '012', 'notice_period_days' => '090', 'reminder_days' => ['060', '07'],
        ]))->assertSessionHasNoErrors();

        $contract = Contract::sole();
        $this->assertSame(12, $contract->renewal_term_months);
        $this->assertSame(90, $contract->notice_period_days);
        $this->assertEqualsCanonicalizing([60, 7], $contract->reminders()->pluck('days_before')->all());
    }

    public function test_spend_messages_name_the_year()
    {
        $store = route('suppliers.spend.store', $this->supplier);
        $year = now()->year;

        $this->assertPlainMessage(
            $this->post($store, ['year' => '2,5', 'amount' => '10', 'currency_code' => 'EUR']),
            'year', "Year must be a whole number from 2000 to {$year}.",
        );

        $this->post($store, ['year' => '0'.$year, 'amount' => '10', 'currency_code' => 'EUR'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_spends', ['supplier_id' => $this->supplier->id, 'year' => $year]);
    }

    public function test_certificate_messages_name_the_fields_and_reminders_accept_a_leading_zero()
    {
        $store = route('suppliers.certificates.store', $this->supplier);
        $typeId = CertificateType::factory()->create()->id;

        $this->assertPlainMessage($this->post($store, ['certificate_type_id' => '']), 'certificate_type_id', 'The type field is required.');
        $this->assertPlainMessage(
            $this->post($store, ['certificate_type_id' => $typeId, 'reference' => str_repeat('x', 101)]),
            'reference', 'The certificate number field must not be longer than 100 characters.',
        );
        $this->assertPlainMessage(
            $this->post($store, ['certificate_type_id' => $typeId, 'reminder_days' => ['2,5']]),
            'reminder_days.0', 'Reminder 1 must be a whole number of days from 1 to 365.',
        );

        $this->post($store, ['certificate_type_id' => $typeId, 'expires_on' => '2028-01-01', 'reminder_days' => ['030']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('certificate_reminders', ['days_before' => 30]);
    }

    public function test_rating_messages_name_the_criterion()
    {
        $criteria = RatingCriterion::query()->inUse()->orderBy('id')->get();
        $delivery = $criteria->firstWhere('name', 'Delivery');
        $scores = $criteria->pluck('id')->mapWithKeys(fn (int $id) => [$id => '4'])->all();

        $this->assertPlainMessage(
            $this->post(route('suppliers.ratings.store', $this->supplier), ['rated_on' => today()->toDateString(), 'scores' => array_replace($scores, [$delivery->id => '9'])]),
            "scores.{$delivery->id}", 'Choose a score for Delivery.',
        );

        $this->post(route('suppliers.ratings.store', $this->supplier), ['rated_on' => today()->toDateString(), 'scores' => array_replace($scores, [$delivery->id => '05'])])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('rating_scores', ['rating_criterion_id' => $delivery->id, 'score' => 5]);
    }

    public function test_rating_weight_messages_name_the_criterion_and_accept_a_leading_zero()
    {
        $weights = RatingCriterion::query()->pluck('weight', 'id')->map(fn (int $weight) => (string) $weight)->all();
        $delivery = RatingCriterion::firstWhere('name', 'Delivery');
        $update = route('admin.rating-criteria.weights.update');

        $this->assertPlainMessage(
            $this->put($update, ['weights' => array_replace($weights, [$delivery->id => '2.5'])]),
            "weights.{$delivery->id}", 'Weight of Delivery must be a whole number from 0 to 100.',
        );

        $this->put($update, ['weights' => array_replace($weights, [$delivery->id => '020'])])->assertSessionHasNoErrors();
        $this->assertSame(20, $delivery->refresh()->weight);
    }

    public function test_comment_messages_call_the_body_a_comment()
    {
        $this->assertPlainMessage($this->post(route('suppliers.comments.store', $this->supplier), ['body' => '']), 'body', 'The comment field is required.');

        $otherSuppliersContract = Contract::factory()->for(Supplier::factory())->create();
        $this->assertPlainMessage(
            $this->post(route('suppliers.comments.store', $this->supplier), ['body' => 'Hello', 'contract_id' => $otherSuppliersContract->id]),
            'contract_id', 'This contract is no longer there. Reload the page.',
        );
    }

    public function test_risk_override_messages_name_the_risk_level()
    {
        $this->assertPlainMessage(
            $this->put(route('suppliers.risk.update', $this->supplier), ['level' => '', 'reason' => 'Audit']),
            'level', 'The risk level field is required.',
        );
    }

    public function test_supplier_messages_name_the_fields()
    {
        $update = route('suppliers.update', $this->supplier);
        $fields = [...$this->supplierFormVersion($this->supplier), 'name' => 'Acme', 'status' => 'active', 'country_code' => 'FI'];

        $this->assertPlainMessage(
            $this->put($update, [...$fields, 'responsible_user_id' => User::factory()->create()->id]),
            'responsible_user_id', 'Choose a responsible buyer from the list.',
        );
        $this->assertPlainMessage($this->put($update, [...$fields, 'name' => str_repeat('x', 256)]), 'name', 'The name field must not be longer than 255 characters.');
        $this->assertPlainMessage($this->put($update, [...$fields, 'category_ids' => ['x']]), 'category_ids.0', 'The category field must be a whole number.');
    }

    public function test_admin_list_messages_name_the_fields()
    {
        $this->assertPlainMessage($this->post(route('admin.categories.store'), ['name' => '']), 'name', 'The name field is required.');
        $this->assertPlainMessage($this->post(route('admin.certificate-types.store'), ['name' => '']), 'name', 'The name field is required.');
        $this->assertPlainMessage($this->post(route('admin.contract-types.store'), ['name' => '']), 'name', 'The name field is required.');
        $this->assertPlainMessage($this->post(route('admin.rating-criteria.store'), ['name' => '']), 'name', 'The name field is required.');
        $this->assertPlainMessage($this->put(route('admin.settings.update'), ['reminder_email' => 'x']), 'reminder_email', 'The reminder email field must be a valid email address.');
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function contract(array $changes = []): array
    {
        return [
            'title' => 'Steel supply',
            'contract_type_id' => ContractType::query()->value('id'),
            'status' => 'active',
            'starts_on' => '2026-01-01',
            'value' => '1000',
            'currency_code' => 'EUR',
            'value_period' => 'total',
            ...$changes,
        ];
    }
}
