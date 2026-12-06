<?php

namespace Tests\Feature\Srm\Api;

use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Compliance\RequiredCertificates;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Http\Requests\Api\V1\ListCertificatesRequest;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * "Read certificates": certificate details, the types and the required certificates each supplier is missing.
 * The files themselves, where they are stored and the reminders never leave the app.
 */
class CertificateApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Supplier $supplier;

    private CertificateType $iso;

    private Certificate $certificate;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->supplier = Supplier::factory()->active()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->iso = CertificateType::factory()->required()->create(['name' => 'ISO 9001']);
        $this->certificate = Certificate::factory()->for($this->supplier)->for($this->iso, 'type')->create();
        $this->headers = $this->headersFor([SrmApiScopes::CERTIFICATES_READ]);
    }

    public function test_a_certificate_is_returned_with_only_the_listed_fields()
    {
        $this->certificate->forceFill([
            'reference' => 'CERT-1234',
            'issued_on' => '2026-01-15',
            'expires_on' => today()->addYears(2)->toDateString(),
            'file_path' => 'companies/secret-folder/certificates/stored-name.pdf',
            'file_name' => 'iso9001.pdf',
            'file_mime_type' => 'application/pdf',
            'file_size' => 183204,
        ])->save();
        $this->certificate->reminders()->create(['days_before' => 77, 'remind_on' => today()->addYears(2)->subDays(77)->toDateString()]);

        $response = $this->getJson(route('api.v1.certificates.show', $this->certificate), $this->headers)
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $this->certificate->id,
                'supplier' => ['id' => $this->supplier->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false],
                'certificate_type' => ['id' => $this->iso->id, 'name' => 'ISO 9001', 'is_required' => true],
                'reference' => 'CERT-1234',
                'issued_on' => '2026-01-15',
                'expires_on' => today()->addYears(2)->toDateString(),
                'status' => 'valid',
                'file' => ['name' => 'iso9001.pdf', 'size' => 183204, 'mime_type' => 'application/pdf'],
                'created_at' => $this->certificate->created_at?->toIso8601String(),
                'updated_at' => $this->certificate->fresh()?->updated_at?->toIso8601String(),
            ]]);

        $this->assertSame([
            'id', 'supplier', 'certificate_type', 'reference', 'issued_on', 'expires_on', 'status', 'file', 'created_at', 'updated_at',
        ], array_keys($response->json('data')));
        $this->assertStringNotContainsString('secret-folder', $response->getContent());
        $this->assertStringNotContainsString('stored-name', $response->getContent());
        $this->assertStringNotContainsString('remind', $response->getContent());
    }

    public function test_a_certificate_without_a_file_or_dates_has_them_empty()
    {
        $this->certificate->forceFill(['reference' => null, 'issued_on' => null, 'expires_on' => null])->save();

        $this->getJson(route('api.v1.certificates.show', $this->certificate), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.reference', null)
            ->assertJsonPath('data.issued_on', null)
            ->assertJsonPath('data.expires_on', null)
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.file', null);
    }

    public function test_the_status_is_the_one_the_app_shows()
    {
        $expired = Certificate::factory()->for($this->supplier)->expired()->create();
        $expiringSoon = Certificate::factory()->for($this->supplier)->expiresInDays(5)->create();

        $this->getJson(route('api.v1.certificates.index'), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->certificate->id, $expired->id, $expiringSoon->id])
            ->assertJsonPath('data.*.status', ['valid', 'expired', 'expiring_soon']);
    }

    public function test_the_list_leaves_out_certificates_of_archived_suppliers_unless_asked()
    {
        $archived = Certificate::factory()->for(Supplier::factory()->archived())->create();

        $this->getJson(route('api.v1.certificates.index'), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->certificate->id]);

        $this->getJson(route('api.v1.certificates.index', ['include_archived' => 'true']), $this->headers)
            ->assertJsonPath('data.*.id', [$this->certificate->id, $archived->id])
            ->assertJsonPath('data.1.supplier.archived', true);

        $this->getJson(route('api.v1.certificates.show', $archived), $this->headers)->assertOk();
    }

    public function test_the_list_filters_by_supplier_type_status_expiry_and_last_change()
    {
        $otherSupplier = Supplier::factory()->create();
        $otherType = CertificateType::factory()->create();
        $ofOtherSupplier = Certificate::factory()->for($otherSupplier)->for($this->iso, 'type')->create(['updated_at' => now()->subDays(10)]);
        $ofOtherType = Certificate::factory()->for($this->supplier)->for($otherType, 'type')->expiresInDays(10)->create(['updated_at' => now()->subDays(10)]);
        $expired = Certificate::factory()->for($otherSupplier)->for($otherType, 'type')->expired()->create(['updated_at' => now()->subDays(10)]);
        $neverExpires = Certificate::factory()->for($otherSupplier)->create(['expires_on' => null, 'updated_at' => now()->subDays(10)]);

        $this->assertListed(['supplier_id' => $otherSupplier->id], [$ofOtherSupplier, $expired, $neverExpires]);
        $this->assertListed(['certificate_type_id' => $otherType->id], [$ofOtherType, $expired]);
        $this->assertListed(['status' => 'valid'], [$this->certificate, $ofOtherSupplier, $neverExpires]);
        $this->assertListed(['status' => 'expiring_soon'], [$ofOtherType]);
        $this->assertListed(['status' => 'expired'], [$expired]);
        $this->assertListed(['expires_before' => today()->addDays(10)->toDateString()], [$expired]);
        $this->assertListed(['expires_before' => today()->addDays(11)->toDateString()], [$ofOtherType, $expired]);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String()], [$this->certificate]);
        $this->assertListed(['supplier_id' => $otherSupplier->id, 'certificate_type_id' => $otherType->id, 'status' => 'expired'], [$expired]);
    }

    public function test_invalid_filters_are_rejected()
    {
        foreach ([
            ['status' => 'nope'], ['supplier_id' => 'abc'], ['supplier_id' => '99999999999999999999999'], ['certificate_type_id' => 0],
            ['expires_before' => 'soon-ish'], ['updated_since' => 'yesterday-ish'], ['include_archived' => 'maybe'],
            ['per_page' => ListCertificatesRequest::MAX_PER_PAGE + 1], ['cursor' => 'garbage'], ['cursor' => (new Cursor(['id' => 'x']))->encode()],
        ] as $query) {
            $this->getJson(route('api.v1.certificates.index', $query), $this->headers)->assertUnprocessable();
        }

        $this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => 'abc']), $this->headers)->assertUnprocessable();
        $this->getJson(route('api.v1.missing-certificates.index', ['per_page' => 0]), $this->headers)->assertUnprocessable();
    }

    public function test_pages_follow_each_other_without_gaps_or_repeats()
    {
        $certificates = collect([$this->certificate, ...Certificate::factory()->count(4)->for($this->supplier)->create()]);

        $first = $this->getJson(route('api.v1.certificates.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.certificates.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($certificates->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_the_list_uses_the_same_number_of_queries_for_any_page_size()
    {
        Certificate::factory()->count(30)->create();

        $this->assertSameQueryCountForPageSizes(route('api.v1.certificates.index', ['per_page' => 3, 'include_archived' => 'true']), route('api.v1.certificates.index', ['per_page' => 30, 'include_archived' => 'true']));
    }

    public function test_certificate_types_are_listed_by_name_with_whether_they_are_required()
    {
        $audit = CertificateType::factory()->create(['name' => 'Audit report']);
        $zeta = CertificateType::factory()->create(['name' => 'Zeta label']);

        $response = $this->getJson(route('api.v1.certificate-types.index'), $this->headers)
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => $audit->id, 'name' => 'Audit report', 'is_required' => false],
                ['id' => $this->iso->id, 'name' => 'ISO 9001', 'is_required' => true],
                ['id' => $zeta->id, 'name' => 'Zeta label', 'is_required' => false],
            ]]);

        $this->assertSame(['data'], array_keys($response->json()));
    }

    public function test_suppliers_missing_required_certificates_are_listed_with_the_types_they_miss()
    {
        $code = CertificateType::factory()->required()->create(['name' => 'Code of conduct']);
        CertificateType::factory()->create(['name' => 'Optional']);
        // Has a valid ISO 9001 from setUp, misses the code of conduct.
        $missingOne = $this->supplier;
        $missingBoth = Supplier::factory()->active()->create();
        Certificate::factory()->for($missingBoth)->for($this->iso, 'type')->expired()->create();
        $compliant = Supplier::factory()->active()->create();
        Certificate::factory()->for($compliant)->for($this->iso, 'type')->create(['expires_on' => null]);
        Certificate::factory()->for($compliant)->for($code, 'type')->create();
        Supplier::factory()->create(['status' => SupplierStatus::Prospect]);
        Supplier::factory()->active()->archived()->create();

        $response = $this->getJson(route('api.v1.missing-certificates.index'), $this->headers)
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    ['supplier' => ['id' => $missingOne->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false], 'certificate_type_ids' => [$code->id]],
                    ['supplier' => ['id' => $missingBoth->id, 'supplier_number' => $missingBoth->supplier_number, 'name' => $missingBoth->name, 'archived' => false], 'certificate_type_ids' => [$this->iso->id, $code->id]],
                ],
                'next_cursor' => null,
            ]);

        $expected = app(RequiredCertificates::class)->missingFor(Supplier::query()->whereNull('archived_at')->orderBy('id')->get());
        $this->assertSame(array_keys($expected), $response->json('data.*.supplier.id'), 'The API and the supplier pages must agree.');

        $this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => $this->iso->id]), $this->headers)
            ->assertJsonPath('data.*.supplier.id', [$missingBoth->id])
            ->assertJsonPath('data.0.certificate_type_ids', [$this->iso->id, $code->id]);

        $this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => $code->id]), $this->headers)
            ->assertJsonPath('data.*.supplier.id', [$missingOne->id, $missingBoth->id]);
    }

    public function test_missing_certificates_pages_follow_each_other_and_use_the_same_number_of_queries()
    {
        $suppliers = collect([$this->supplier, ...Supplier::factory()->active()->count(4)->create()]);
        CertificateType::factory()->required()->create();

        $first = $this->getJson(route('api.v1.missing-certificates.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.missing-certificates.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($suppliers->pluck('id')->all(), [...$first->json('data.*.supplier.id'), ...$second->json('data.*.supplier.id')]);
        $this->assertNull($second->json('next_cursor'));

        Supplier::factory()->active()->count(20)->create();
        $this->assertSameQueryCountForPageSizes(route('api.v1.missing-certificates.index', ['per_page' => 2]), route('api.v1.missing-certificates.index', ['per_page' => 25]));
    }

    public function test_every_certificate_endpoint_needs_a_token()
    {
        foreach ($this->endpoints() as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_a_client_without_read_certificates_is_forbidden()
    {
        $headers = $this->headersFor([SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::CONTRACTS_READ, 'projects:read']);

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_another_companys_certificates_are_never_shown()
    {
        $otherCompany = Company::factory()->create();
        [$theirs, $theirSupplierMissingOne] = app(CurrentCompany::class)->runAs($otherCompany, function () {
            $type = CertificateType::factory()->required()->create(['name' => 'Their type']);

            return [Certificate::factory()->for($type, 'type')->create(), Supplier::factory()->active()->create()];
        });

        $this->getJson(route('api.v1.certificates.show', $theirs->id), $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson(route('api.v1.certificates.index', ['include_archived' => 'true']), $this->headers)->assertJsonPath('data.*.id', [$this->certificate->id]);
        $this->getJson(route('api.v1.certificates.index', ['supplier_id' => $theirs->supplier_id]), $this->headers)->assertJsonPath('data', []);
        $this->getJson(route('api.v1.certificate-types.index'), $this->headers)->assertJsonPath('data.*.id', [$this->iso->id]);
        $this->getJson(route('api.v1.missing-certificates.index', ['certificate_type_id' => $theirs->certificate_type_id]), $this->headers)->assertJsonPath('data', []);
        $this->assertNotContains($theirSupplierMissingOne->id, $this->getJson(route('api.v1.missing-certificates.index'), $this->headers)->json('data.*.supplier.id'));
    }

    public function test_unknown_and_impossible_ids_are_not_found_with_the_same_answer()
    {
        foreach ([route('api.v1.certificates.show', 999999), '/api/v1/certificates/abc', '/api/v1/certificates/99999999999999999999999', '/api/v1/certificates/9223372036854775807'] as $url) {
            $this->getJson($url, $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<Certificate>  $expected
     */
    private function assertListed(array $query, array $expected): void
    {
        $this->getJson(route('api.v1.certificates.index', $query), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (Certificate $certificate) => $certificate->id, $expected));
    }

    private function assertSameQueryCountForPageSizes(string $smallPageUrl, string $bigPageUrl): void
    {
        // The first call also records when the client was last used; counting starts after it.
        $this->getJson($smallPageUrl, $this->headers)->assertOk();

        DB::enableQueryLog();
        $this->getJson($smallPageUrl, $this->headers)->assertOk();
        $smallPage = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->getJson($bigPageUrl, $this->headers)->assertOk();

        $this->assertSame($smallPage, count(DB::getQueryLog()));
    }

    /**
     * @return list<string>
     */
    private function endpoints(): array
    {
        return [
            route('api.v1.certificates.index'),
            route('api.v1.certificates.show', $this->certificate),
            route('api.v1.certificate-types.index'),
            route('api.v1.missing-certificates.index'),
        ];
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function headersFor(array $scopes): array
    {
        return ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient($scopes))];
    }
}
