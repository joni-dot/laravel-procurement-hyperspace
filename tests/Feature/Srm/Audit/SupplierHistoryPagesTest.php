<?php

namespace Tests\Feature\Srm\Audit;

use App\Models\User;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A supplier's and a contract's History pages show what the reader may see on the records' own pages, nothing
 * more (README "Audit log").
 */
class SupplierHistoryPagesTest extends TestCase
{
    use ReadsAuditEntries;
    use RefreshDatabase;

    private User $buyer;

    private Supplier $supplier;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->buyer()->create();
        $this->actingAs($this->buyer);
        $this->supplier = Supplier::factory()->create(['name' => 'Nordic Steel Oy']);
        $this->contract = Contract::factory()->for($this->supplier)->create(['title' => 'Steel supply']);
        SupplierSpend::factory()->for($this->supplier)->create(['year' => 2025]);
        Comment::factory()->for($this->supplier)->create(['contract_id' => $this->contract->id, 'user_id' => $this->buyer->id]);
        Comment::factory()->for($this->supplier)->create(['user_id' => $this->buyer->id]);
        Supplier::factory()->create(['name' => 'Someone Else Ab']);
    }

    public function test_buyers_and_admins_see_the_whole_supplier_history_with_contracts_and_spend()
    {
        foreach ([$this->buyer, User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get(route('suppliers.history', $this->supplier))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('srm/suppliers/History')
                    ->where('supplier', ['id' => $this->supplier->id, 'name' => 'Nordic Steel Oy'])
                    ->where('history.data', fn ($entries) => collect($entries)->pluck('subject.type')->sort()->values()->all()
                        === ['Comment', 'Comment', 'Contract', 'Spend', 'Supplier'])
                    ->where('history.data.0.actor', ['type' => 'user', 'name' => $this->buyer->name]));
        }
    }

    public function test_a_viewers_supplier_history_has_no_contract_or_spend_entries()
    {
        $this->actingAs(User::factory()->create())->get(route('suppliers.history', $this->supplier))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('history.data', fn ($entries) => collect($entries)->pluck('subject.type')->sort()->values()->all() === ['Comment', 'Supplier']));
    }

    public function test_an_archived_suppliers_history_still_opens_and_shows_the_archiving()
    {
        $this->post(route('suppliers.archive', $this->supplier))->assertRedirect();

        $this->actingAs(User::factory()->create())->get(route('suppliers.history', $this->supplier))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('history.data.0.event', 'Archived')
                ->where('history.data.0.subject.url', route('suppliers.show', $this->supplier, absolute: false)));
    }

    public function test_a_contracts_history_has_its_own_entries_for_those_who_may_see_contract_details()
    {
        $other = Contract::factory()->for($this->supplier)->create();

        $this->get(route('suppliers.contracts.history', [$this->supplier, $this->contract]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('srm/suppliers/contracts/History')
                ->where('contract', ['id' => $this->contract->id, 'title' => 'Steel supply'])
                ->has('history.data', 2)
                ->where('history.data.1.subject.name', 'Steel supply')
                ->where('history.data.1.subject.url', route('suppliers.contracts.show', [$this->supplier, $this->contract], absolute: false))
                ->where('history.data.0.subject.type', 'Comment'));

        $this->assertNotSame($other->id, $this->contract->id);
        $this->actingAs(User::factory()->create())->get(route('suppliers.contracts.history', [$this->supplier, $this->contract]))->assertForbidden();
    }

    public function test_a_contract_of_another_supplier_is_not_found_through_this_suppliers_address()
    {
        $elsewhere = Supplier::factory()->create();

        $this->get(route('suppliers.contracts.history', [$elsewhere, $this->contract]))->assertNotFound();
    }

    public function test_the_contact_of_a_deleted_entry_is_shown_without_a_name()
    {
        $contact = Contact::factory()->for($this->supplier)->create(['name' => 'Maija Meikäläinen']);

        $this->get(route('suppliers.history', $this->supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('history.data.0.subject.name', 'Maija Meikäläinen'));

        $contact->delete();

        $this->get(route('suppliers.history', $this->supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('history.data.0.event', 'Deleted')
                ->where('history.data.0.subject.name', null)
                ->where('history.data.1.subject.name', null));
    }

    public function test_each_page_takes_the_same_queries_with_2_or_20_entries()
    {
        $people = User::factory()->buyer()->count(3)->create();
        $pages = [route('suppliers.history', $this->supplier), route('suppliers.contracts.history', [$this->supplier, $this->contract])];
        $this->addChanges(2, $people);
        $this->actingAs($this->buyer)->get($pages[0]);

        $few = array_map(fn (string $page) => $this->countQueries(fn () => $this->actingAs($this->buyer)->get($page)->assertOk()), $pages);
        $this->addChanges(20, $people);
        $many = array_map(fn (string $page) => $this->countQueries(fn () => $this->actingAs($this->buyer)->get($page)->assertOk()), $pages);

        $this->assertSame($few, $many);
    }

    /**
     * Changes of every kind the pages name: people as actors and in fields, references and live names.
     *
     * @param  iterable<User>  $people
     */
    private function addChanges(int $count, iterable $people): void
    {
        $people = collect($people);
        $types = ContractType::query()->orderBy('id')->take(2)->get();

        foreach (range(1, $count) as $number) {
            $this->actingAs($people[$number % $people->count()]);
            $this->supplier->update(['city' => "City {$number}", 'responsible_user_id' => $people[($number + 1) % $people->count()]->id]);
            $this->contract->update([
                'title' => "Steel supply {$number}",
                'owner_user_id' => $people[$number % $people->count()]->id,
                'contract_type_id' => $types[$number % 2]->id,
            ]);
            Contact::factory()->for($this->supplier)->create();
        }
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
