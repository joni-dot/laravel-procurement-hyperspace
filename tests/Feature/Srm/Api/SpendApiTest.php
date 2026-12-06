<?php

namespace Tests\Feature\Srm\Api;

use App\Actions\ApiClients\RevokeApiClient;
use App\Api\ApiScopes;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Enums\Currency;
use App\Modules\Srm\Http\Requests\Api\V1\ListSpendRequest;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Spend is restricted data: in the app only buyers and admins see it, so only a client with "Read spend" reaches it,
 * whatever else it may read. Amounts are money and stay exact: decimal strings, never floats.
 */
class SpendApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Supplier $supplier;

    private SupplierSpend $spend;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->supplier = Supplier::factory()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->spend = SupplierSpend::factory()->for($this->supplier)->create(['year' => 2025, 'amount' => '125000', 'currency_code' => Currency::Eur]);
        $this->client = $this->createApiClient([SrmApiScopes::SPEND_READ]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_spend_is_listed_with_only_the_listed_fields()
    {
        $response = $this->getJson(route('api.v1.spend.index'), $this->headers)
            ->assertOk()
            ->assertExactJson([
                'data' => [[
                    'id' => $this->spend->id,
                    'supplier' => ['id' => $this->supplier->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false],
                    'year' => 2025,
                    'amount' => '125000.00',
                    'currency_code' => 'EUR',
                    'created_at' => $this->spend->created_at?->toIso8601String(),
                    'updated_at' => $this->spend->updated_at?->toIso8601String(),
                ]],
                'next_cursor' => null,
            ]);

        $this->assertSame(['data', 'next_cursor'], array_keys($response->json()));
        $this->assertSame(['id', 'supplier', 'year', 'amount', 'currency_code', 'created_at', 'updated_at'], array_keys($response->json('data.0')));
    }

    /**
     * A float would turn the largest amounts the form accepts into something else, and 0.1 + 0.2 into 0.30000000000000004.
     */
    public function test_amounts_stay_exact_decimal_strings()
    {
        $this->spend->update(['amount' => '9999999999999.99', 'currency_code' => Currency::Sek]);
        SupplierSpend::factory()->for($this->supplier)->create(['year' => 2024, 'amount' => '0.1']);

        $response = $this->getJson(route('api.v1.spend.index'), $this->headers)->assertOk();

        $this->assertSame(['9999999999999.99', '0.10'], $response->json('data.*.amount'));
        $this->assertSame(['SEK', 'EUR'], $response->json('data.*.currency_code'));
        $this->assertStringContainsString('"amount":"9999999999999.99"', (string) $response->getContent());
    }

    public function test_the_list_leaves_out_spend_of_archived_suppliers_unless_asked()
    {
        $archived = SupplierSpend::factory()->for(Supplier::factory()->archived())->create();

        $this->assertListed([], [$this->spend]);
        $this->getJson(route('api.v1.spend.index', ['include_archived' => 'true']), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->spend->id, $archived->id])
            ->assertJsonPath('data.1.supplier.archived', true);
        $this->assertListed(['include_archived' => '0'], [$this->spend]);
    }

    public function test_the_list_filters_by_supplier_year_and_last_change()
    {
        $this->spend->forceFill(['updated_at' => now()->subDays(10)])->saveQuietly();
        $other = Supplier::factory()->create();
        $ofOther = SupplierSpend::factory()->for($other)->create(['year' => 2025]);
        $earlier = SupplierSpend::factory()->for($this->supplier)->create(['year' => 2024]);

        $this->assertListed(['supplier_id' => $other->id], [$ofOther]);
        $this->assertListed(['year' => 2025], [$this->spend, $ofOther]);
        $this->assertListed(['year' => 2024, 'supplier_id' => $this->supplier->id], [$earlier]);
        $this->assertListed(['year' => 2001], []);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String()], [$ofOther, $earlier]);
    }

    public function test_invalid_filters_are_rejected()
    {
        $cursorOfAnotherKind = (new Cursor(['id' => 'not-a-number']))->encode();

        foreach ([
            ['supplier_id' => 'abc'], ['supplier_id' => '99999999999999999999999'], ['supplier_id' => 0], ['year' => 'last'],
            ['year' => 1999], ['year' => 2101], ['year' => 2025.5], ['year' => '99999999999999999999999'], ['year' => [2025]],
            ['updated_since' => 'yesterday-ish'], ['include_archived' => 'maybe'], ['per_page' => ListSpendRequest::MAX_PER_PAGE + 1],
            ['per_page' => 0], ['cursor' => 'garbage'], ['cursor' => $cursorOfAnotherKind],
        ] as $query) {
            $this->getJson(route('api.v1.spend.index', $query), $this->headers)->assertUnprocessable();
        }
    }

    public function test_pages_follow_each_other_without_gaps_or_repeats()
    {
        $spend = collect([$this->spend, ...collect([2020, 2021, 2022, 2023])->map(fn (int $year) => SupplierSpend::factory()->for($this->supplier)->create(['year' => $year]))]);

        $first = $this->getJson(route('api.v1.spend.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.spend.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($spend->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_the_list_uses_the_same_number_of_queries_for_any_page_size()
    {
        SupplierSpend::factory()->count(40)->create();

        // The first call also records when the client was last used; counting starts after it.
        $this->getJson(route('api.v1.spend.index', ['per_page' => 1]), $this->headers)->assertOk();

        DB::enableQueryLog();
        $this->getJson(route('api.v1.spend.index', ['per_page' => 5]), $this->headers)->assertOk();
        $smallPage = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->getJson(route('api.v1.spend.index', ['per_page' => 40, 'include_archived' => 'true']), $this->headers)->assertOk()->assertJsonCount(40, 'data');

        $this->assertSame($smallPage, count(DB::getQueryLog()));
    }

    public function test_only_the_columns_shown_are_read()
    {
        DB::enableQueryLog();
        $this->getJson(route('api.v1.spend.index', ['year' => 2025]), $this->headers)->assertOk();

        $spendQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "supplier_spends"'));

        $this->assertNotEmpty($spendQueries);
        foreach ($spendQueries as $sql) {
            $this->assertStringNotContainsString('*', $sql);
        }
    }

    public function test_spend_needs_a_token()
    {
        $this->getJson(route('api.v1.spend.index'))->assertUnauthorized();
        $this->getJson(route('api.v1.spend.index'), ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
    }

    /**
     * Spend is restricted: no other scope, however wide, opens it.
     */
    public function test_a_client_with_every_other_scope_is_forbidden()
    {
        $everyOther = array_values(array_diff(app(ApiScopes::class)->values(), [SrmApiScopes::SPEND_READ]));
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient($everyOther))];

        $this->assertNotEmpty($everyOther);
        $this->getJson(route('api.v1.spend.index'), $headers)
            ->assertForbidden()
            ->assertJsonMissingPath('data');
    }

    public function test_a_token_asked_without_read_spend_is_forbidden_even_for_a_client_that_has_it()
    {
        $client = $this->createApiClient([SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::SPEND_READ]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client, SrmApiScopes::SUPPLIERS_READ)];

        $this->getJson(route('api.v1.spend.index'), $headers)->assertForbidden();
    }

    public function test_a_revoked_client_is_refused()
    {
        app(RevokeApiClient::class)->handle($this->client);
        $this->forgetRememberedClients();

        $this->getJson(route('api.v1.spend.index'), $this->headers)->assertUnauthorized();
    }

    public function test_another_companys_spend_is_never_seen()
    {
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => SupplierSpend::factory()->create(['year' => 2025]));

        $this->assertListed(['include_archived' => 'true'], [$this->spend]);
        $this->assertListed(['supplier_id' => $theirs->supplier_id], []);
        $this->assertListed(['year' => 2025], [$this->spend]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<SupplierSpend>  $spend
     */
    private function assertListed(array $query, array $spend): void
    {
        $this->getJson(route('api.v1.spend.index', $query), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (SupplierSpend $each) => $each->id, $spend));
    }
}
