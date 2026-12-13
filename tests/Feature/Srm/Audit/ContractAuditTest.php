<?php

namespace Tests\Feature\Srm\Audit;

use App\Models\User;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Document;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * A contract's entries, and those of its comments and documents, carry its contract_id, so its history finds
 * them and only people who may see contract details see them (README "Audit log").
 */
class ContractAuditTest extends TestCase
{
    use ReadsAuditEntries;
    use RefreshDatabase, SendsFormVersions;

    private Supplier $supplier;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = $this->withoutAudit(fn () => Supplier::factory()->create());
        $this->buyer = User::factory()->buyer()->create();
        $this->actingAs($this->buyer);
    }

    public function test_creating_a_contract_records_its_fields_and_reminders_in_one_entry()
    {
        $this->post(route('suppliers.contracts.store', $this->supplier), [...$this->validInput(), 'owner_user_id' => $this->buyer->id])
            ->assertSessionHasNoErrors();

        $contract = Contract::sole();
        $entry = $this->entriesOf('srm.contract')->sole();

        $this->assertSame(['created', 'Steel supply', $this->supplier->id, $contract->id], [
            $entry->event, $entry->subject_label, $entry->getAttribute('supplier_id'), $entry->getAttribute('contract_id'),
        ]);
        $this->assertSame([null, 'Steel supply'], $entry->changes['title']);
        $this->assertSame([null, $contract->contract_type_id], $entry->changes['contract_type_id']);
        $this->assertSame([null, $this->buyer->id], $entry->changes['owner_user_id']);
        $this->assertSame([null, today()->addDays(200)->toDateString()], $entry->changes['ends_on']);
        $this->assertSame([null, '120000.50'], $entry->changes['value']);
        $this->assertSame([null, ['14', '60']], $entry->changes['reminders']);
        $this->assertNull($entry->changes['notes']);
        $this->assertArrayNotHasKey('action_by', $entry->changes);
        $this->assertNotKept('Negotiated');
    }

    public function test_changing_the_reminders_alone_is_recorded_and_unchanged_reminders_are_not()
    {
        $this->post(route('suppliers.contracts.store', $this->supplier), $this->validInput())->assertSessionHasNoErrors();
        $contract = Contract::sole();

        $this->put(route('suppliers.contracts.update', [$this->supplier, $contract]), [...$this->validInput(), ...$this->contractFormVersion($contract)])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->entriesOf('srm.contract'));

        $this->put(route('suppliers.contracts.update', [$this->supplier, $contract]), [...$this->validInput(), ...$this->contractFormVersion($contract), 'reminder_days' => [60]])->assertSessionHasNoErrors();
        $this->assertSame(['reminders' => [['14', '60'], ['60']]], $this->entriesOf('srm.contract')->last()?->changes);

        $this->put(route('suppliers.contracts.update', [$this->supplier, $contract]), [...$this->validInput(), ...$this->contractFormVersion($contract), 'reminder_days' => [60], 'ends_on' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['ends_on' => [today()->addDays(200)->toDateString(), null], 'reminders' => [['60'], null]], $this->entriesOf('srm.contract')->last()?->changes);
    }

    public function test_comments_and_documents_on_a_contract_carry_its_id_and_never_the_comment_text()
    {
        Storage::fake('local');
        $contract = $this->withoutAudit(fn () => Contract::factory()->for($this->supplier)->create());

        $this->post(route('suppliers.comments.store', $this->supplier), ['body' => 'They want a longer notice period.', 'contract_id' => $contract->id])
            ->assertSessionHasNoErrors();
        $this->post(route('suppliers.comments.store', $this->supplier), ['body' => 'Called them.'])->assertSessionHasNoErrors();
        $this->post(route('suppliers.contracts.documents.store', [$this->supplier, $contract]), [
            'file' => UploadedFile::fake()->create('signed contract.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        [$onContract, $onSupplier] = $this->entriesOf('srm.comment')->all();
        $this->assertSame([$this->supplier->id, $contract->id, ['body' => null]], [$onContract->getAttribute('supplier_id'), $onContract->getAttribute('contract_id'), $onContract->changes]);
        $this->assertSame([$this->supplier->id, null], [$onSupplier->getAttribute('supplier_id'), $onSupplier->getAttribute('contract_id')]);
        $this->assertNotKept('notice period');

        $document = $this->entriesOf('srm.document')->sole();
        $this->assertSame(['signed contract.pdf', $contract->id, ['file_name' => [null, 'signed contract.pdf']]], [
            $document->subject_label, $document->getAttribute('contract_id'), $document->changes,
        ]);
    }

    public function test_editing_and_deleting_a_comment_says_only_that()
    {
        $this->post(route('suppliers.comments.store', $this->supplier), ['body' => 'First thoughts.'])->assertSessionHasNoErrors();
        $comment = $this->supplier->comments()->sole();

        $this->put(route('suppliers.comments.update', [$this->supplier, $comment]), ['body' => 'Second thoughts.'])->assertSessionHasNoErrors();
        $this->delete(route('suppliers.comments.destroy', [$this->supplier, $comment]))->assertRedirect();

        $this->assertSame([['created', ['body' => null]], ['updated', ['body' => null]], ['deleted', null]],
            $this->entriesOf('srm.comment')->map(fn ($entry) => [$entry->event, $entry->changes])->all());
        $this->assertNotKept('thoughts');
    }

    public function test_deleting_a_contract_keeps_its_title_and_renewing_one_names_the_system()
    {
        $contract = $this->withoutAudit(fn () => Contract::factory()->for($this->supplier)->create([
            'title' => 'Cleaning',
            'status' => 'active',
            'auto_renews' => true,
            'renewal_term_months' => 12,
            'ends_on' => today()->subDay(),
        ]));

        auth()->logout();
        $this->artisan('app:renew-contracts')->assertSuccessful();

        $renewal = $this->entriesOf('srm.contract')->sole();
        $this->assertSame(['system', null, ['ends_on' => [today()->subDay()->toDateString(), today()->subDay()->addMonthsNoOverflow(12)->toDateString()]]], [
            $renewal->actor_type, $renewal->actor_user_id, $renewal->changes,
        ]);

        $this->actingAs($this->buyer)->delete(route('suppliers.contracts.destroy', [$this->supplier, $contract]))->assertRedirect();

        $deleted = $this->entriesOf('srm.contract')->last();
        $this->assertSame(['deleted', 'Cleaning', $contract->id], [$deleted?->event, $deleted?->subject_label, $deleted?->getAttribute('contract_id')]);
    }

    public function test_deleting_a_contract_records_its_documents_and_comments_and_its_old_entries_lead_to_the_supplier()
    {
        $contract = Contract::factory()->for($this->supplier)->create(['title' => 'Cleaning']);
        $document = Document::factory()->for($this->supplier)->create(['contract_id' => $contract->id, 'file_name' => 'scope.pdf']);
        $comment = Comment::factory()->for($this->supplier)->create(['contract_id' => $contract->id]);

        $this->delete(route('suppliers.contracts.destroy', [$this->supplier, $contract]))->assertRedirect();

        $this->assertSame([[$document->id, 'scope.pdf', $contract->id]], $this->entriesOf('srm.document')->where('event', 'deleted')
            ->map(fn ($entry) => [$entry->subject_id, $entry->subject_label, $entry->getAttribute('contract_id')])->values()->all());
        $this->assertSame([$comment->id], $this->entriesOf('srm.comment')->where('event', 'deleted')->pluck('subject_id')->all());

        // The contract's page is gone, so none of its entries lead there any more.
        $urls = collect($this->get(route('suppliers.history', $this->supplier))->viewData('page')['props']['history']['data'])->pluck('subject.url')->unique()->values()->all();
        $this->assertSame([route('suppliers.show', $this->supplier, absolute: false)], $urls);
    }

    /**
     * @return array<string, mixed>
     */
    private function validInput(): array
    {
        return [
            'title' => 'Steel supply',
            'contract_number' => 'C-100',
            'contract_type_id' => ContractType::query()->value('id'),
            'status' => 'active',
            'starts_on' => today()->toDateString(),
            'ends_on' => today()->addDays(200)->toDateString(),
            'value' => '120000.50',
            'currency_code' => 'EUR',
            'value_period' => 'yearly',
            'notes' => 'Negotiated in 2026.',
            'reminder_days' => [60, 14],
        ];
    }
}
