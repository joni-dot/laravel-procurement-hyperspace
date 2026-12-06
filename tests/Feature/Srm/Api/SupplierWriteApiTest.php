<?php

namespace Tests\Feature\Srm\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierRecordChecks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems add suppliers and change their details (README "API for other systems"). Only the listed
 * fields may be sent: status, archiving, risk, the responsible buyer and notes stay decisions made in the app.
 */
class SupplierWriteApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private const array FORBIDDEN_KEYS = [
        'status' => 'blocked',
        'notes' => 'Internal',
        'responsible_user_id' => 1,
        'archived' => true,
        'archived_at' => '2026-01-01T00:00:00+00:00',
        'risk_override' => 'low',
        'id' => 5,
        'nmae' => 'Typo Ltd',
        'address' => ['city' => 'Turku'],
    ];

    private ApiClient $client;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->client = $this->createApiClient(['suppliers:read', 'suppliers:write']);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_without_a_token_nothing_is_saved()
    {
        $supplier = Supplier::factory()->create(['name' => 'Old name']);

        $this->postJson(route('api.v1.suppliers.store'), ['name' => 'New', 'country_code' => 'FI'])->assertUnauthorized();
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => 'New name'])->assertUnauthorized();

        $this->assertSame(1, Supplier::query()->count());
        $this->assertSame('Old name', $supplier->fresh()?->name);
    }

    public function test_both_scopes_are_needed()
    {
        $supplier = Supplier::factory()->create(['name' => 'Old name']);
        $readOnly = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient(['suppliers:read']))];
        $writeOnly = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, 'suppliers:write')];

        foreach ([$readOnly, $writeOnly] as $headers) {
            $this->postJson(route('api.v1.suppliers.store'), ['name' => 'New', 'country_code' => 'FI'], $headers)->assertForbidden();
            $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => 'New name'], $headers)->assertForbidden();
        }

        $this->assertSame(1, Supplier::query()->count());
        $this->assertSame('Old name', $supplier->fresh()?->name);
    }

    public function test_a_supplier_is_added_as_active_with_its_fields_and_categories()
    {
        [$steel, $wood] = [Category::factory()->create(['name' => 'Steel']), Category::factory()->create(['name' => 'Wood'])];

        $response = $this->postJson(route('api.v1.suppliers.store'), [
            'name' => 'Example Fasteners Ltd',
            'supplier_number' => 'S-1001',
            'country_code' => 'fi',
            'business_id' => '1234567-1',
            'vat_number' => 'fi 1234 5671',
            'street_address' => 'Example Street 1',
            'postal_code' => '00100',
            'city' => 'Helsinki',
            'website' => 'fasteners.example.com',
            'email' => 'Sales@Fasteners.example.com',
            'phone' => '+358 40 000 0000',
            'payment_terms' => '30 days net',
            'currency_code' => 'EUR',
            'delivery_term' => 'DAP',
            'delivery_place' => 'Helsinki',
            'category_ids' => [$wood->id, $steel->id],
        ], $this->headers)->assertCreated();

        $supplier = Supplier::query()->sole();
        $response->assertHeader('Location', route('api.v1.suppliers.show', $supplier))
            ->assertJsonPath('data.id', $supplier->id)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.country_code', 'FI')
            ->assertJsonPath('data.vat_number', 'FI12345671')
            ->assertJsonPath('data.website', 'https://fasteners.example.com')
            ->assertJsonPath('data.email', 'sales@fasteners.example.com')
            ->assertJsonPath('data.categories', ['Steel', 'Wood']);
        $this->assertSame(SupplierStatus::Active, $supplier->status);
        $this->assertNull($supplier->responsible_user_id);
        $this->assertSame('S-1001', $supplier->supplier_number);

        // The answer is the same as reading the supplier.
        $this->assertSame($this->getJson(route('api.v1.suppliers.show', $supplier), $this->headers)->json(), $response->json());
    }

    public function test_a_new_supplier_needs_a_name_and_a_country_and_may_have_no_categories()
    {
        $this->postJson(route('api.v1.suppliers.store'), [], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'country_code']);
        $this->assertSame(0, Supplier::query()->count());

        $this->postJson(route('api.v1.suppliers.store'), ['name' => 'Bare Ltd', 'country_code' => 'SE'], $this->headers)
            ->assertCreated()
            ->assertJsonPath('data.categories', [])
            ->assertJsonPath('data.supplier_number', null);
    }

    public function test_every_key_that_is_not_a_writable_field_is_refused_and_nothing_is_saved()
    {
        $supplier = Supplier::factory()->active()->create(['name' => 'Old name']);

        foreach (self::FORBIDDEN_KEYS as $key => $value) {
            $this->postJson(route('api.v1.suppliers.store'), ['name' => 'New Ltd', 'country_code' => 'FI', $key => $value], $this->headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$key => "This field can't be set through the API."]);

            $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => 'New name', $key => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key]);
        }

        $this->assertSame(1, Supplier::query()->count());
        $this->assertSame(['Old name', SupplierStatus::Active], [$supplier->fresh()?->name, $supplier->fresh()?->status]);
    }

    public function test_a_body_that_is_not_json_is_refused()
    {
        $supplier = Supplier::factory()->create(['name' => 'Old name']);

        $this->call('PATCH', route('api.v1.suppliers.update', $supplier), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
        ], '{"name": "New name",')->assertUnprocessable();

        $this->assertSame('Old name', $supplier->fresh()?->name);
    }

    public function test_a_change_touches_only_the_fields_sent()
    {
        $supplier = Supplier::factory()->active()->create([
            'name' => 'Old name', 'city' => 'Turku', 'email' => 'old@example.com', 'notes' => 'Internal',
        ]);
        $category = Category::factory()->create();
        $supplier->categories()->attach($category);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => 'New name', 'email' => 'NEW@example.com'], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.name', 'New name')
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.address.city', 'Turku')
            ->assertJsonPath('data.categories', [$category->name]);

        $supplier->refresh();
        $this->assertSame(['New name', 'new@example.com', 'Turku', 'Internal', SupplierStatus::Active], [
            $supplier->name, $supplier->email, $supplier->city, $supplier->notes, $supplier->status,
        ]);
        $this->assertSame([$category->id], $supplier->categories()->pluck('categories.id')->all());
    }

    public function test_an_empty_change_changes_nothing()
    {
        $supplier = Supplier::factory()->create();
        $entries = AuditEntry::query()->count();

        $this->patchJson(route('api.v1.suppliers.update', $supplier), [], $this->headers)->assertOk()->assertJsonPath('data.id', $supplier->id);

        $this->assertSame($entries, AuditEntry::query()->count());
    }

    public function test_null_clears_a_field_that_may_be_empty_but_not_the_name_or_the_country()
    {
        $supplier = Supplier::factory()->create(['name' => 'Old name', 'country_code' => 'FI', 'business_id' => null, 'city' => 'Turku', 'currency_code' => 'EUR']);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['city' => null, 'currency_code' => null], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.address.city', null)
            ->assertJsonPath('data.currency_code', null);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => null, 'country_code' => null], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['name', 'country_code']);
        $this->assertSame(['Old name', 'FI'], [$supplier->fresh()?->name, $supplier->fresh()?->country_code]);
    }

    public function test_the_field_rules_are_the_forms()
    {
        $supplier = Supplier::factory()->create();

        $this->patchJson(route('api.v1.suppliers.update', $supplier), [
            'name' => str_repeat('a', 256), 'country_code' => 'XX', 'website' => 'ftp://example.com',
            'phone' => 'call me', 'currency_code' => 'XYZ', 'delivery_term' => 'NOPE', 'email' => 'not an email',
        ], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'country_code', 'website', 'phone', 'currency_code', 'delivery_term', 'email'])
            ->assertJsonValidationErrors(['phone' => 'The phone number may only contain digits, spaces and + ( ) -.']);
    }

    public function test_a_business_id_is_checked_against_the_country_the_supplier_will_have()
    {
        Supplier::factory()->create(['country_code' => 'SE', 'business_id' => '556677-8899']);
        $supplier = Supplier::factory()->create(['country_code' => 'NO', 'business_id' => '556677-8899']);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['country_code' => 'SE'], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['business_id' => 'A supplier from this country already has this business ID.']);
        $this->assertSame('NO', $supplier->fresh()?->country_code);

        // The Finnish format check also follows the country the supplier will have.
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['country_code' => 'FI'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['business_id']);

        // Its own business ID is no clash.
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['business_id' => '556677-8899', 'city' => 'Oslo'], $this->headers)
            ->assertOk();
    }

    public function test_a_supplier_number_is_unique_in_the_company()
    {
        Supplier::factory()->create(['supplier_number' => 'S-1']);
        $supplier = Supplier::factory()->create(['supplier_number' => 'S-2']);

        // A resend after a timeout is refused when it carries the number.
        $this->postJson(route('api.v1.suppliers.store'), ['name' => 'Again Ltd', 'country_code' => 'FI', 'supplier_number' => 'S-1'], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['supplier_number' => 'Another supplier already has this supplier number.']);
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['supplier_number' => 'S-1'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_number']);
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['supplier_number' => 'S-2'], $this->headers)->assertOk();

        // Another company's numbers are no clash.
        $other = Company::factory()->create();
        $this->inCompany($other, fn () => Supplier::factory()->create(['supplier_number' => 'S-3']));
        $this->postJson(route('api.v1.suppliers.store'), ['name' => 'Third Ltd', 'country_code' => 'FI', 'supplier_number' => 'S-3'], $this->headers)
            ->assertCreated();
    }

    public function test_categories_must_be_the_companys_own_and_not_too_many()
    {
        $supplier = Supplier::factory()->create();
        $own = Category::factory()->create();
        $other = Company::factory()->create();
        $foreign = $this->inCompany($other, fn () => Category::factory()->create());

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => [$own->id, $foreign->id]], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['category_ids']);
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => range(1, SupplierRecordChecks::MAX_CATEGORIES + 5)], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_ids']);
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => [$own->id, $own->id]], $this->headers)
            ->assertUnprocessable();
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => 'all'], $this->headers)
            ->assertUnprocessable();

        $this->assertSame(0, $supplier->categories()->count());
    }

    public function test_an_empty_category_list_takes_every_category_away()
    {
        $supplier = Supplier::factory()->create();
        $supplier->categories()->attach(Category::factory()->count(2)->create());

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => []], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.categories', []);
    }

    public function test_another_companys_unknown_or_impossible_supplier_is_not_found()
    {
        $other = Company::factory()->create();
        $foreign = $this->inCompany($other, fn () => Supplier::factory()->create(['name' => 'Foreign name']));

        foreach ([$foreign->id, 999999, '99999999999999999999999', 'abc'] as $id) {
            $this->patchJson("/api/v1/suppliers/{$id}", ['name' => 'Taken over'], $this->headers)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
        }

        $this->assertSame('Foreign name', $this->inCompany($other, fn () => $foreign->fresh()?->name));
    }

    public function test_an_archived_supplier_is_not_changed_until_it_is_restored_in_the_app()
    {
        config(['app.debug' => false]);
        $supplier = Supplier::factory()->archived()->create(['name' => 'Old name']);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['name' => 'New name'], $this->headers)
            ->assertConflict()
            ->assertExactJson(['message' => 'This supplier is archived. Restore it in the app to make changes.']);

        $this->assertSame('Old name', $supplier->fresh()?->name);
    }

    public function test_the_audit_entry_names_the_api_client_with_the_categories_in_the_same_entry()
    {
        $category = Category::factory()->create(['name' => 'Steel']);

        $id = $this->postJson(route('api.v1.suppliers.store'), ['name' => 'New Ltd', 'country_code' => 'FI', 'category_ids' => [$category->id]], $this->headers)
            ->assertCreated()
            ->json('data.id');
        $this->patchJson(route('api.v1.suppliers.update', $id), ['city' => 'Turku', 'category_ids' => []], $this->headers)->assertOk();

        $entries = AuditEntry::query()->where('subject_type', Supplier::auditDefinition()->subjectType)->where('subject_id', $id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        foreach ($entries as $entry) {
            $this->assertSame([AuditActor::API_CLIENT, null, $this->client->id], [$entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id]);
        }
        $this->assertSame(['Steel'], $entries[0]->changes['categories'][1]);
        $this->assertSame([['Steel'], null], $entries[1]->changes['categories']);
        $this->assertArrayHasKey('city', $entries[1]->changes);
    }

    public function test_the_body_is_never_logged()
    {
        $log = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('api')->andReturn($log);

        $this->postJson(route('api.v1.suppliers.store'), ['name' => 'Secret Supplier Ltd', 'country_code' => 'FI', 'email' => 'hidden@example.com'], $this->headers)
            ->assertCreated();

        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'API request'
            && $context['method'] === 'POST'
            && $context['status'] === 201
            && ! str_contains((string) json_encode($context), 'Secret Supplier')
            && ! str_contains((string) json_encode($context), 'hidden@example.com'));
    }

    /**
     * Only the JSON body counts. Fields in the address would also end up in the API log and in proxies' logs.
     */
    public function test_fields_in_the_address_are_refused_never_saved_and_never_logged()
    {
        $log = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('api')->andReturn($log);
        $supplier = Supplier::factory()->create(['name' => 'Old name', 'email' => 'old@example.com']);
        $suppliers = Supplier::query()->count();

        $this->patchJson(route('api.v1.suppliers.update', [$supplier, 'email' => 'leak@example.com', 'name' => 'Query name']), [], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['email', 'name']);
        $this->postJson(route('api.v1.suppliers.store', ['name' => 'Query Ltd', 'country_code' => 'FI']), [], $this->headers)
            ->assertUnprocessable();
        $this->postJson(route('api.v1.suppliers.store', ['city' => 'Turku']), ['name' => 'Body Ltd', 'country_code' => 'FI'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['city']);

        $this->assertSame(['Old name', 'old@example.com'], [$supplier->fresh()?->name, $supplier->fresh()?->email]);
        $this->assertSame($suppliers, Supplier::query()->count());
        $log->shouldNotHaveReceived('info', [Mockery::any(), Mockery::on(fn (array $context) => str_contains((string) json_encode($context), 'leak@example.com')
            || str_contains((string) json_encode($context), 'Query'))]);
    }

    /**
     * Another request (an ERP retrying after a timeout) can save the same number between the check and the save.
     */
    public function test_a_number_taken_while_saving_is_refused_like_any_taken_number()
    {
        $clash = ['supplier_number' => 'S-9', 'business_id' => '1234567-1'];
        foreach ($clash as $field => $value) {
            $raced = false;
            Supplier::creating(function () use (&$raced, $field, $value): void {
                if (! $raced) {
                    $raced = true;
                    Supplier::factory()->create([$field => $value, 'country_code' => 'FI']);
                }
            });

            $this->postJson(route('api.v1.suppliers.store'), ['name' => "Race {$field} Ltd", 'country_code' => 'FI', $field => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$field]);

            Supplier::flushEventListeners();
            Supplier::boot();
        }
    }

    /**
     * Two workers of one system changing the same supplier wait for each other, so the second sees the first's
     * categories, adds nothing twice and records the right "before" list.
     */
    public function test_a_change_locks_the_supplier_before_reading_its_categories()
    {
        $supplier = Supplier::factory()->create();
        $category = Category::factory()->create();

        DB::enableQueryLog();
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => [$category->id]], $this->headers)->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $lock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from "suppliers"') && str_contains($sql, 'for update'));
        $categoriesRead = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from "categories"') && str_contains($sql, 'category_supplier'));
        $this->assertNotFalse($lock);
        $this->assertNotFalse($categoriesRead);
        $this->assertLessThan($categoriesRead, $lock);
    }

    /**
     * A value stored before a rule was tightened must not block changes to other fields.
     */
    public function test_a_change_checks_the_fields_sent_not_old_values_it_did_not_send()
    {
        $supplier = Supplier::factory()->create(['country_code' => 'SE', 'business_id' => 'HRB 1']);
        Supplier::query()->whereKey($supplier->id)->update(['phone' => 'ext. 12']);

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['city' => 'Turku'], $this->headers)->assertOk();

        // A new country is checked with the business ID the supplier keeps.
        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['country_code' => 'FI'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['business_id']);
        $this->assertSame('SE', $supplier->fresh()?->country_code);
    }

    /**
     * Systems that sync with updated_since must see a change of categories.
     */
    public function test_changing_only_the_categories_counts_as_a_change_of_the_supplier()
    {
        $supplier = Supplier::factory()->create();
        Supplier::query()->whereKey($supplier->id)->update(['updated_at' => '2026-01-01 00:00:00']);
        $category = Category::factory()->create();

        $this->patchJson(route('api.v1.suppliers.update', $supplier), ['category_ids' => [$category->id]], $this->headers)->assertOk();

        $this->assertTrue($supplier->fresh()?->updated_at?->isAfter('2026-06-01'));
    }

    public function test_a_change_takes_the_same_number_of_queries_whatever_the_number_of_categories()
    {
        [$first, $second] = Supplier::factory()->count(2)->create()->all();
        $old = Category::factory()->create();
        $first->categories()->attach($old);
        $second->categories()->attach($old);
        $few = Category::factory()->count(1)->create()->modelKeys();
        $many = Category::factory()->count(8)->create()->modelKeys();
        $this->getJson(route('api.v1.suppliers.show', $first), $this->headers)->assertOk();

        $this->assertSame(
            $this->queriesOf(fn () => $this->patchJson(route('api.v1.suppliers.update', $first), ['city' => 'A', 'category_ids' => $few], $this->headers)->assertOk()),
            $this->queriesOf(fn () => $this->patchJson(route('api.v1.suppliers.update', $second), ['city' => 'B', 'category_ids' => $many], $this->headers)->assertOk()),
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inCompany(Company $company, callable $callback): mixed
    {
        return app(CurrentCompany::class)->runAs($company, $callback);
    }

    private function queriesOf(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
