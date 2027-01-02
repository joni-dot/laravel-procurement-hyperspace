<?php

namespace Tests\Feature\Srm\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems set a supplier's spend for a year (README "API for other systems"). A supplier has one amount per
 * year, so sending it twice is harmless. Money is stored exactly as sent.
 */
class SpendWriteApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Supplier $supplier;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 10:00:00');
        $this->setUpPassportKeys();
        $this->supplier = Supplier::factory()->create();
        $this->client = $this->createApiClient(['spend:read', 'spend:write']);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_a_token_with_both_scopes_is_needed()
    {
        $url = route('api.v1.suppliers.spend.update', [$this->supplier, 2025]);
        $body = ['amount' => 100, 'currency_code' => 'EUR'];

        $this->putJson($url, $body)->assertUnauthorized();
        foreach (['spend:read', 'spend:write'] as $onlyScope) {
            $this->putJson($url, $body, ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, $onlyScope)])->assertForbidden();
        }

        $this->assertSame(0, SupplierSpend::query()->count());
    }

    public function test_a_new_year_is_added_and_sending_it_again_replaces_it()
    {
        $created = $this->send(2025, ['amount' => '125000.50', 'currency_code' => 'EUR'])
            ->assertCreated()
            ->assertJsonPath('data.supplier.id', $this->supplier->id)
            ->assertJsonPath('data.year', 2025)
            ->assertJsonPath('data.amount', '125000.50')
            ->assertJsonPath('data.currency_code', 'EUR');
        $this->assertSame($this->listed(), $created->json('data'));

        $replaced = $this->send(2025, ['amount' => 90, 'currency_code' => 'SEK'])
            ->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'))
            ->assertJsonPath('data.amount', '90.00')
            ->assertJsonPath('data.currency_code', 'SEK');
        $this->assertSame($this->listed(), $replaced->json('data'));

        $this->send(2024, ['amount' => 1, 'currency_code' => 'EUR'])->assertCreated();
        $this->assertSame(2, $this->supplier->spends()->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function exactAmounts(): array
    {
        return [
            'a large number with cents' => ['9999999999998.99', '9999999999998.99'],
            'a large decimal string' => ['"9999999999998.99"', '9999999999998.99'],
            'the largest amount' => ['9999999999999', '9999999999999.00'],
            'a number floats cannot hold' => ['1234567890123.45', '1234567890123.45'],
            'one decimal' => ['0.1', '0.10'],
            'zero' => ['0', '0.00'],
            'minus zero as a number' => ['-0', '0.00'],
            'cents as text' => ['"0.5"', '0.50'],
            'a number with an exponent' => ['1.25e3', '1250.00'],
        ];
    }

    #[DataProvider('exactAmounts')]
    public function test_amounts_are_stored_exactly_as_sent(string $json, string $stored)
    {
        $this->sendRaw('{"amount": '.$json.', "currency_code": "EUR"}')->assertCreated()->assertJsonPath('data.amount', $stored);

        $this->assertSame($stored, DB::table('supplier_spends')->value('amount'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedAmounts(): array
    {
        return [
            'a decimal comma' => ['"1234,56"'],
            'commas between thousands' => ['"1,234"'],
            'three decimals' => ['1.234'],
            'three decimals as text' => ['"1.234"'],
            'below zero' => ['-1'],
            'above the largest' => ['10000000000000'],
            'far above the largest' => ['1e300'],
            'too large for a number' => ['1e999'],
            'an exponent as text' => ['"1e999999999"'],
            'null' => ['null'],
            'empty' => ['""'],
            'a list' => ['[1]'],
            'true' => ['true'],
            'a word' => ['"much"'],
            'a plus sign' => ['"+5"'],
            'no digit after the point' => ['"5."'],
            'no digit before the point' => ['".5"'],
            'minus zero as text' => ['"-0"'],
        ];
    }

    #[DataProvider('refusedAmounts')]
    public function test_other_amounts_are_refused(string $json)
    {
        $this->sendRaw('{"amount": '.$json.', "currency_code": "EUR"}')->assertUnprocessable()->assertOnlyJsonValidationErrors(['amount']);

        $this->assertSame(0, SupplierSpend::query()->count());
    }

    public function test_both_fields_are_needed_and_nothing_else_may_be_sent()
    {
        $this->send(2025, [])->assertUnprocessable()->assertOnlyJsonValidationErrors(['amount', 'currency_code']);
        $this->send(2025, ['amount' => 1])->assertUnprocessable()->assertOnlyJsonValidationErrors(['currency_code']);
        $this->send(2025, ['amount' => 1, 'currency_code' => 'XYZ'])->assertUnprocessable()->assertOnlyJsonValidationErrors(['currency_code']);

        foreach (['year' => 2024, 'supplier_id' => 1, 'id' => 1, 'note' => 'x'] as $key => $value) {
            $this->send(2025, ['amount' => 1, 'currency_code' => 'EUR', $key => $value])
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key]);
        }
        $this->putJson(route('api.v1.suppliers.spend.update', [$this->supplier, 2025, 'amount' => 1]), ['amount' => 1, 'currency_code' => 'EUR'], $this->headers)
            ->assertUnprocessable();

        $this->assertSame(0, SupplierSpend::query()->count());
    }

    public function test_the_year_is_one_the_spend_form_takes()
    {
        $body = ['amount' => 1, 'currency_code' => 'EUR'];

        foreach ([1999, 2027, 9999, '0000'] as $year) {
            $this->send($year, $body)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['year' => 'Year must be a whole number from 2000 to 2026.']);
        }
        foreach (['abc', '25', '20255', '2025.5', '99999999999999999999999'] as $notAYear) {
            $this->send($notAYear, $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->assertSame(0, SupplierSpend::query()->count());

        $this->send(2000, $body)->assertCreated();
        $this->send(2026, $body)->assertCreated();
    }

    public function test_another_companys_or_an_unknown_supplier_is_not_found()
    {
        $other = Company::factory()->create();
        $foreign = app(CurrentCompany::class)->runAs($other, fn () => Supplier::factory()->create());

        foreach ([$foreign->id, 999999, 'abc', '99999999999999999999999'] as $id) {
            $this->putJson("/api/v1/suppliers/{$id}/spend/2025", ['amount' => 1, 'currency_code' => 'EUR'], $this->headers)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
        }

        $this->assertSame(0, app(CurrentCompany::class)->runAs($other, fn () => SupplierSpend::query()->count()));
    }

    public function test_an_archived_suppliers_spend_is_not_changed()
    {
        config(['app.debug' => false]);
        $this->supplier = Supplier::factory()->archived()->create();
        $spend = SupplierSpend::factory()->for($this->supplier)->create(['year' => 2025, 'amount' => 5]);

        foreach ([2024, 2025] as $year) {
            $this->send($year, ['amount' => 1, 'currency_code' => 'EUR'])
                ->assertConflict()
                ->assertExactJson(['message' => 'This supplier is archived. Restore it in the app to make changes.']);
        }

        $this->assertSame(['5.00'], $this->supplier->spends()->pluck('amount')->all());
        $this->assertSame('5.00', $spend->fresh()?->amount);
    }

    public function test_changes_are_recorded_under_the_api_client_and_an_unchanged_amount_is_not()
    {
        $this->send(2025, ['amount' => 100, 'currency_code' => 'EUR'])->assertCreated();
        $this->send(2025, ['amount' => 200, 'currency_code' => 'EUR'])->assertOk();
        $before = $this->listed();

        $this->travel(5)->minutes();
        $this->send(2025, ['amount' => '200.0', 'currency_code' => 'EUR'])->assertOk();

        $this->assertSame($before, $this->listed());
        $entries = AuditEntry::query()->where('subject_type', SupplierSpend::auditDefinition()->subjectType)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        foreach ($entries as $entry) {
            $this->assertSame([AuditActor::API_CLIENT, $this->client->id, $this->supplier->id], [$entry->actor_type, $entry->actor_api_client_id, $entry->getAttribute('supplier_id')]);
        }
        $this->assertSame(['amount'], array_keys($entries[1]->changes));
    }

    /**
     * Two requests for a new year wait for each other on the supplier. The lock is the weaker one that lets the app's
     * form add a record of the supplier meanwhile: with "for update" the two waited for each other for good.
     */
    public function test_the_supplier_is_locked_before_the_year_is_looked_up()
    {
        DB::enableQueryLog();
        $this->send(2025, ['amount' => 1, 'currency_code' => 'EUR'])->assertCreated();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $lock = $queries->search(fn (string $sql) => str_contains($sql, 'from "suppliers"') && str_ends_with($sql, 'for no key update'));
        $lookup = $queries->search(fn (string $sql) => str_contains($sql, 'from "supplier_spends"'));
        $this->assertNotFalse($lock);
        $this->assertNotFalse($lookup);
        $this->assertLessThan($lookup, $lock);
        $this->assertFalse($queries->contains(fn (string $sql) => str_contains($sql, 'from "suppliers"') && str_ends_with($sql, 'for update')));
    }

    /**
     * The app's form doesn't wait for the API, so it can add the year just after the API looked for it.
     */
    public function test_a_year_a_person_adds_meanwhile_is_replaced_or_left_when_it_is_the_same()
    {
        foreach ([2024 => ['amount' => '100.00', 'changed' => true], 2025 => ['amount' => '200.00', 'changed' => false]] as $year => $added) {
            $entries = AuditEntry::query()->count();
            $this->addAfterTheLookup($year, $added['amount']);

            $this->send($year, ['amount' => 200, 'currency_code' => 'EUR'])->assertOk()->assertJsonPath('data.amount', '200.00');

            $spend = $this->supplier->spends()->where('year', $year)->sole();
            $this->assertSame('200.00', $spend->amount);
            $this->assertSame($added['changed'], $spend->updated_at?->toDateString() !== '2026-01-01');
            $this->assertSame($added['changed'] ? ['updated'] : [], AuditEntry::query()->orderBy('id')->skip($entries)->take(5)->pluck('event')->all());
        }
    }

    private function addAfterTheLookup(int $year, string $amount): void
    {
        $added = false;
        DB::listen(function (QueryExecuted $query) use (&$added, $year, $amount): void {
            if (! $added && str_contains($query->sql, 'from "supplier_spends"') && in_array($year, $query->bindings)) {
                $added = true;
                DB::table('supplier_spends')->insert([
                    'company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'year' => $year,
                    'amount' => $amount, 'currency_code' => 'EUR', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01',
                ]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function send(int|string $year, array $body): TestResponse
    {
        return $this->putJson("/api/v1/suppliers/{$this->supplier->id}/spend/{$year}", $body, $this->headers);
    }

    /**
     * The body as another system writes it: PHP would write some numbers differently.
     *
     * @return TestResponse<Response>
     */
    private function sendRaw(string $json): TestResponse
    {
        return $this->call('PUT', "/api/v1/suppliers/{$this->supplier->id}/spend/2025", server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
        ], content: $json);
    }

    /**
     * @return array<string, mixed> the supplier's 2025 spend as GET lists it
     */
    private function listed(): array
    {
        return $this->getJson(route('api.v1.spend.index', ['supplier_id' => $this->supplier->id, 'year' => 2025]), $this->headers)->assertOk()->json('data.0');
    }
}
