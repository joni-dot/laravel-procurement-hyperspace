<?php

namespace Tests\Feature\Srm\Api;

use App\Actions\ApiClients\RevokeApiClient;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Enums\ContractHealth;
use App\Modules\Srm\Enums\ContractStatus;
use App\Modules\Srm\Enums\ContractValuePeriod;
use App\Modules\Srm\Enums\Currency;
use App\Modules\Srm\Http\Requests\Api\V1\ListContractsRequest;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Document;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Contracts are restricted data: only a client with "Read contracts" reaches them, and even then no money,
 * notes, owner, files, comments or reminders leave the app. Those columns are never even read.
 */
class ContractApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Supplier $supplier;

    private Contract $contract;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->supplier = Supplier::factory()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->contract = Contract::factory()->for($this->supplier)->create();
        $this->client = $this->createApiClient([SrmApiScopes::CONTRACTS_READ]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_a_contract_is_returned_with_only_the_listed_fields()
    {
        $type = ContractType::factory()->create(['name' => 'Framework']);
        $contract = Contract::factory()->for($this->supplier)->for($type, 'type')->autoRenewing(12, 90)->create([
            'title' => 'Framework agreement',
            'contract_number' => 'C-2026-01',
            'starts_on' => '2026-01-01',
            'ends_on' => '2030-12-31',
        ]);

        $response = $this->getJson(route('api.v1.contracts.show', $contract->id), $this->headers)
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $contract->id,
                'supplier' => ['id' => $this->supplier->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false],
                'title' => 'Framework agreement',
                'contract_number' => 'C-2026-01',
                'contract_type' => ['id' => $type->id, 'name' => 'Framework'],
                'status' => 'active',
                'starts_on' => '2026-01-01',
                'ends_on' => '2030-12-31',
                'auto_renews' => true,
                'renewal_term_months' => 12,
                'notice_period_days' => 90,
                'action_by' => '2030-10-02',
                'health' => 'active',
                'created_at' => $contract->created_at?->toIso8601String(),
                'updated_at' => $contract->updated_at?->toIso8601String(),
            ]]);

        $this->assertSame([
            'id', 'supplier', 'title', 'contract_number', 'contract_type', 'status', 'starts_on', 'ends_on', 'auto_renews',
            'renewal_term_months', 'notice_period_days', 'action_by', 'health', 'created_at', 'updated_at',
        ], array_keys($response->json('data')));
    }

    public function test_money_notes_the_owner_files_comments_and_reminders_never_appear()
    {
        $owner = User::factory()->buyer()->create(['name' => 'Olivia Ownerby', 'email' => 'olivia.owner@example.com']);
        $this->contract->type()->firstOrFail()->update(['name' => 'Service']);
        $this->contract->update([
            'title' => 'Supply agreement',
            'owner_user_id' => $owner->id,
            'value' => '987654.32',
            'currency_code' => Currency::Sek,
            'value_period' => ContractValuePeriod::Monthly,
            'notes' => 'Internal: walk-away price',
        ]);
        $this->contract->reminders()->create(['days_before' => 45, 'remind_on' => today()->addDays(200)]);
        Document::factory()->for($this->supplier)->create(['contract_id' => $this->contract->id, 'file_name' => 'secret-terms.pdf']);
        Comment::factory()->aboutContract($this->contract)->create(['body' => 'They asked for a discount']);

        foreach ([route('api.v1.contracts.show', $this->contract->id), route('api.v1.contracts.index')] as $url) {
            $body = (string) $this->getJson($url, $this->headers)->assertOk()->getContent();

            foreach (['987654', 'SEK', 'monthly', 'walk-away', 'Olivia', 'olivia.owner', 'secret-terms', 'discount', 'value', 'currency', 'notes', 'owner', 'reminder', 'document', 'comment'] as $hidden) {
                $this->assertStringNotContainsStringIgnoringCase($hidden, $body, "{$url} shows {$hidden}");
            }
        }
    }

    public function test_the_hidden_columns_are_never_read_from_the_database()
    {
        DB::enableQueryLog();
        $this->getJson(route('api.v1.contracts.show', $this->contract->id), $this->headers)->assertOk();
        $this->getJson(route('api.v1.contracts.index', ['status' => 'active', 'action_by_before' => '2099-01-01']), $this->headers)->assertOk();

        $contractQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "contracts"'));

        $this->assertNotEmpty($contractQueries);
        foreach ($contractQueries as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            foreach (['value', 'currency_code', 'value_period', 'notes', 'owner_user_id'] as $column) {
                $this->assertStringNotContainsString($column, $sql);
            }
        }
    }

    public function test_health_agrees_with_the_contract_page()
    {
        $contracts = collect([
            Contract::factory()->for($this->supplier)->create(['status' => ContractStatus::Draft]),
            Contract::factory()->for($this->supplier)->create(['status' => ContractStatus::Terminated]),
            Contract::factory()->for($this->supplier)->create(['ends_on' => null]),
            Contract::factory()->for($this->supplier)->endsInDays(-1)->create(),
            Contract::factory()->for($this->supplier)->endsInDays(0)->create(),
            Contract::factory()->for($this->supplier)->endsInDays(ContractHealth::ACTION_SOON_DAYS - 1)->create(),
            Contract::factory()->for($this->supplier)->endsInDays(ContractHealth::ACTION_SOON_DAYS)->create(),
            Contract::factory()->for($this->supplier)->autoRenewing(12, 30)->endsInDays(10)->create(),
        ]);

        $response = $this->getJson(route('api.v1.contracts.index'), $this->headers)->assertOk();
        $health = array_combine($response->json('data.*.id'), $response->json('data.*.health'));

        foreach ($contracts as $contract) {
            $this->assertSame($contract->fresh()?->health()->value, $health[$contract->id], "Contract ending {$contract->ends_on?->toDateString()}");
        }
        $this->assertEqualsCanonicalizing(
            ['draft', 'terminated', 'active', 'expired', 'action_soon'],
            array_values(array_unique([...$health])),
        );
    }

    public function test_the_list_leaves_out_contracts_of_archived_suppliers_unless_asked()
    {
        $archived = Contract::factory()->for(Supplier::factory()->archived())->create();

        $this->getJson(route('api.v1.contracts.index'), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->contract->id])
            ->assertJsonPath('next_cursor', null);

        $this->getJson(route('api.v1.contracts.index', ['include_archived' => 'true']), $this->headers)
            ->assertJsonPath('data.*.id', [$this->contract->id, $archived->id])
            ->assertJsonPath('data.1.supplier.archived', true);

        $this->getJson(route('api.v1.contracts.show', $archived->id), $this->headers)->assertOk();
    }

    public function test_the_list_filters_by_supplier_type_status_and_last_change()
    {
        $this->contract->forceFill(['updated_at' => now()->subDays(10)])->saveQuietly();
        $type = ContractType::factory()->create();
        $other = Supplier::factory()->create();
        $ofOther = Contract::factory()->for($other)->for($type, 'type')->create();
        $draft = Contract::factory()->for($this->supplier)->for($type, 'type')->create(['status' => ContractStatus::Draft]);

        $this->assertListed(['supplier_id' => $other->id], [$ofOther]);
        $this->assertListed(['contract_type_id' => $type->id], [$ofOther, $draft]);
        $this->assertListed(['status' => 'draft'], [$draft]);
        $this->assertListed(['status' => 'active', 'supplier_id' => $this->supplier->id], [$this->contract]);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String()], [$ofOther, $draft]);
    }

    public function test_action_by_before_lists_contracts_to_act_on_before_that_day()
    {
        $this->contract->update(['ends_on' => null]);
        $dayBefore = Contract::factory()->for($this->supplier)->create(['ends_on' => '2027-03-31']);
        $onTheDay = Contract::factory()->for($this->supplier)->create(['ends_on' => '2027-04-01']);
        $noticeFirst = Contract::factory()->for($this->supplier)->autoRenewing(12, 90)->create(['ends_on' => '2027-06-01']);

        $this->assertListed(['action_by_before' => '2027-04-01'], [$dayBefore, $noticeFirst]);
        $this->assertListed(['action_by_before' => '2027-04-02'], [$dayBefore, $onTheDay, $noticeFirst]);
        $this->assertListed(['action_by_before' => '2027-03-01'], []);
    }

    public function test_invalid_filters_are_rejected()
    {
        $cursorOfAnotherKind = (new Cursor(['id' => 'not-a-number']))->encode();

        foreach ([
            ['status' => 'expired'], ['status' => ['active']], ['supplier_id' => 'abc'], ['supplier_id' => '99999999999999999999999'],
            ['contract_type_id' => 1.5], ['updated_since' => 'yesterday-ish'], ['action_by_before' => 'soon'],
            ['include_archived' => 'maybe'], ['per_page' => ListContractsRequest::MAX_PER_PAGE + 1], ['per_page' => 0],
            ['cursor' => 'garbage'], ['cursor' => $cursorOfAnotherKind],
        ] as $query) {
            $this->getJson(route('api.v1.contracts.index', $query), $this->headers)->assertUnprocessable();
        }
    }

    public function test_pages_follow_each_other_without_gaps_or_repeats()
    {
        $contracts = collect([$this->contract, ...Contract::factory()->count(4)->for($this->supplier)->create()]);

        $first = $this->getJson(route('api.v1.contracts.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.contracts.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($contracts->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_the_list_uses_the_same_number_of_queries_for_any_page_size()
    {
        Contract::factory()->count(40)->create();

        // The first call also records when the client was last used; counting starts after it.
        $this->getJson(route('api.v1.contracts.index', ['per_page' => 1]), $this->headers)->assertOk();

        DB::enableQueryLog();
        $this->getJson(route('api.v1.contracts.index', ['per_page' => 5]), $this->headers)->assertOk();
        $smallPage = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->getJson(route('api.v1.contracts.index', ['per_page' => 40, 'include_archived' => 'true']), $this->headers)->assertOk()->assertJsonCount(40, 'data');

        $this->assertSame($smallPage, count(DB::getQueryLog()));
    }

    public function test_contract_types_are_listed_by_name()
    {
        // A new company starts with a few types of its own.
        ContractType::query()->whereDoesntHave('contracts')->delete();
        $framework = ContractType::factory()->create(['name' => 'Framework']);
        $nda = ContractType::factory()->create(['name' => 'NDA']);
        $annual = ContractType::factory()->create(['name' => 'Annual service']);
        $service = $this->contract->type()->firstOrFail();
        $service->update(['name' => 'Service']);

        $response = $this->getJson(route('api.v1.contract-types.index'), $this->headers)->assertOk();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame(
            array_map(fn (ContractType $type) => ['id' => $type->id, 'name' => $type->name], [$annual, $framework, $nda, $service]),
            $response->json('data'),
        );
    }

    public function test_every_contract_endpoint_needs_a_token()
    {
        foreach ($this->endpoints() as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_a_client_without_read_contracts_is_forbidden()
    {
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient([SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::CERTIFICATES_READ, 'projects:read']))];

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_a_token_asked_without_read_contracts_is_forbidden_even_for_a_client_that_has_it()
    {
        $client = $this->createApiClient([SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::CONTRACTS_READ]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client, SrmApiScopes::SUPPLIERS_READ)];

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_a_revoked_client_is_refused()
    {
        app(RevokeApiClient::class)->handle($this->client);
        $this->forgetRememberedClients();

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $this->headers)->assertUnauthorized();
        }
    }

    public function test_another_companys_contracts_and_types_are_never_seen()
    {
        $otherCompany = Company::factory()->create();
        $theirs = app(CurrentCompany::class)->runAs($otherCompany, fn () => Contract::factory()->create());
        $theirType = app(CurrentCompany::class)->runAs($otherCompany, fn () => $theirs->type()->firstOrFail());

        $this->assertNotFoundAnswers([route('api.v1.contracts.show', $theirs->id)]);
        $this->getJson(route('api.v1.contracts.index', ['include_archived' => 'true']), $this->headers)->assertJsonPath('data.*.id', [$this->contract->id]);
        $this->getJson(route('api.v1.contracts.index', ['supplier_id' => $theirs->supplier_id]), $this->headers)->assertOk()->assertJsonPath('data', []);
        $this->getJson(route('api.v1.contracts.index', ['contract_type_id' => $theirType->id]), $this->headers)->assertOk()->assertJsonPath('data', []);
        $this->assertNotContains($theirType->id, $this->getJson(route('api.v1.contract-types.index'), $this->headers)->json('data.*.id'));
    }

    public function test_unknown_and_impossible_ids_are_not_found()
    {
        $this->assertNotFoundAnswers([
            route('api.v1.contracts.show', 999999),
            '/api/v1/contracts/abc',
            '/api/v1/contracts/99999999999999999999999',
            '/api/v1/contracts/9223372036854775807',
            '/api/v1/contracts/-1',
        ]);
    }

    /**
     * @return list<string>
     */
    private function endpoints(): array
    {
        return [
            route('api.v1.contracts.index'),
            route('api.v1.contracts.show', $this->contract->id),
            route('api.v1.contract-types.index'),
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<Contract>  $contracts
     */
    private function assertListed(array $query, array $contracts): void
    {
        $this->getJson(route('api.v1.contracts.index', $query), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (Contract $contract) => $contract->id, $contracts));
    }

    /**
     * Another company's contract looks exactly like an id that doesn't exist.
     *
     * @param  list<string>  $urls
     */
    private function assertNotFoundAnswers(array $urls): void
    {
        foreach ($urls as $url) {
            $this->getJson($url, $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }
}
