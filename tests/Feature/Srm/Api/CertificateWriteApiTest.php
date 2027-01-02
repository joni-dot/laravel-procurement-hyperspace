<?php

namespace Tests\Feature\Srm\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateReminder;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems add certificates and change their details (README "API for other systems"). Files and reminder
 * settings stay in the app.
 */
class CertificateWriteApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Supplier $supplier;

    private CertificateType $type;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->supplier = Supplier::factory()->active()->create();
        $this->type = CertificateType::factory()->create(['name' => 'ISO 9001']);
        $this->client = $this->createApiClient(['certificates:read', 'certificates:write']);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_a_token_with_both_scopes_is_needed()
    {
        $certificate = $this->certificate(['reference' => 'OLD']);

        $this->postJson(route('api.v1.certificates.store'), $this->body())->assertUnauthorized();
        $this->patchJson(route('api.v1.certificates.update', $certificate), ['reference' => 'NEW'])->assertUnauthorized();
        foreach (['certificates:read', 'certificates:write'] as $onlyScope) {
            $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, $onlyScope)];
            $this->postJson(route('api.v1.certificates.store'), $this->body(), $headers)->assertForbidden();
            $this->patchJson(route('api.v1.certificates.update', $certificate), ['reference' => 'NEW'], $headers)->assertForbidden();
        }

        $this->assertSame(['OLD'], Certificate::query()->pluck('reference')->all());
    }

    public function test_a_certificate_is_added_with_the_reminders_the_apps_form_starts_with()
    {
        $response = $this->add($this->body(['reference' => 'C-1', 'issued_on' => '2026-01-15', 'expires_on' => '2029-01-14']))->assertCreated();

        $certificate = Certificate::query()->sole();
        $response->assertHeader('Location', route('api.v1.certificates.show', $certificate))
            ->assertJsonPath('data.supplier.id', $this->supplier->id)
            ->assertJsonPath('data.certificate_type.id', $this->type->id)
            ->assertJsonPath('data.reference', 'C-1')
            ->assertJsonPath('data.issued_on', '2026-01-15')
            ->assertJsonPath('data.expires_on', '2029-01-14')
            ->assertJsonPath('data.file', null);
        $this->assertSame($this->getJson(route('api.v1.certificates.show', $certificate), $this->headers)->json(), $response->json());
        $this->assertSame([14 => '2028-12-31', 60 => '2028-11-15'], $this->remindersOf($certificate));
    }

    public function test_a_certificate_may_have_only_a_supplier_and_a_type()
    {
        $this->add([])->assertUnprocessable()->assertOnlyJsonValidationErrors(['supplier_id', 'certificate_type_id']);

        $id = $this->add($this->body())
            ->assertCreated()
            ->assertJsonPath('data.reference', null)
            ->assertJsonPath('data.expires_on', null)
            ->assertJsonPath('data.status', 'valid')
            ->json('data.id');
        $this->assertSame([], $this->remindersOf(Certificate::query()->findOrFail($id)));
    }

    public function test_fields_are_checked_as_in_the_form()
    {
        $certificate = $this->certificate();

        foreach ([
            'certificate_type_id' => [999999, null, 'abc', [1], '99999999999999999999999'],
            'reference' => [str_repeat('a', 101), 12, ['a']],
            'issued_on' => ['15.1.2026', '2026-02-30', '1899-12-31', 20260115, ['2026-01-15']],
            'expires_on' => ['soon', '0000-01-01', 5, true],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->add($this->body([$field => $value]))->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);
                $this->change($certificate, [$field => $value])->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);
            }
        }

        // Laravel reads true as 1, which could be a real id.
        foreach ([$this->add($this->body(['certificate_type_id' => true, 'supplier_id' => true])), $this->change($certificate, ['certificate_type_id' => true])] as $response) {
            $response->assertUnprocessable()->assertJsonValidationErrors(['certificate_type_id' => 'Send a number, not true or false.']);
        }
        $this->add($this->body(['supplier_id' => true]))->assertUnprocessable()->assertOnlyJsonValidationErrors(['supplier_id' => 'Send a number, not true or false.']);

        $this->assertSame(1, Certificate::query()->count());
    }

    /**
     * An admin can remove a type between the check of the fields and the save; the database would then refuse it.
     */
    public function test_a_supplier_or_type_removed_since_the_check_is_refused_like_an_unknown_one()
    {
        $certificate = $this->certificate();
        $removeDuringCheck = function (string $table, int $id): void {
            $removed = false;
            DB::listen(function (QueryExecuted $query) use (&$removed, $table, $id): void {
                if (! $removed && str_contains($query->sql, 'select count(*) as "aggregate" from "'.$table.'"') && in_array($id, $query->bindings)) {
                    $removed = true;
                    DB::table($table)->delete($id);
                }
            });
        };

        $type = CertificateType::factory()->create();
        $removeDuringCheck('certificate_types', $type->id);
        $this->add($this->body(['certificate_type_id' => $type->id]))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['certificate_type_id' => 'The selected type is invalid.']);

        $type = CertificateType::factory()->create();
        $removeDuringCheck('certificate_types', $type->id);
        $this->change($certificate, ['certificate_type_id' => $type->id])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['certificate_type_id' => 'The selected type is invalid.']);

        $supplier = Supplier::factory()->create();
        $removeDuringCheck('suppliers', $supplier->id);
        $this->add($this->body(['supplier_id' => $supplier->id]))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_id' => 'The selected supplier is invalid.']);

        $this->assertSame([$this->type->id], Certificate::query()->pluck('certificate_type_id')->all());
    }

    public function test_every_other_field_is_refused()
    {
        $certificate = $this->certificate(['reference' => 'OLD']);

        foreach (['file' => 'x', 'reminder_days' => [30], 'file_name' => 'x.pdf', 'file_path' => 'x', 'status' => 'valid', 'id' => 3] as $key => $value) {
            $this->add($this->body([$key => $value]))->assertUnprocessable()->assertOnlyJsonValidationErrors([$key]);
            $this->change($certificate, ['reference' => 'NEW', $key => $value])->assertUnprocessable()->assertOnlyJsonValidationErrors([$key]);
        }
        // A certificate never moves to another supplier.
        $this->change($certificate, ['supplier_id' => Supplier::factory()->create()->id])->assertUnprocessable()->assertOnlyJsonValidationErrors(['supplier_id']);
        $this->patchJson(route('api.v1.certificates.update', [$certificate, 'reference' => 'NEW']), [], $this->headers)->assertUnprocessable();

        $this->assertSame(['OLD'], Certificate::query()->pluck('reference')->all());
    }

    public function test_the_expiry_date_is_not_before_the_issue_date_whichever_of_them_is_sent()
    {
        $certificate = $this->certificate(['issued_on' => '2026-01-10', 'expires_on' => '2027-01-10']);

        $this->add($this->body(['issued_on' => '2026-02-01', 'expires_on' => '2026-01-31']))->assertUnprocessable()->assertOnlyJsonValidationErrors(['expires_on']);
        foreach ([
            ['issued_on' => '2026-02-01', 'expires_on' => '2026-01-31'],
            ['expires_on' => '2026-01-09'],
            ['issued_on' => '2027-01-11'],
        ] as $dates) {
            $this->change($certificate, $dates)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['expires_on' => 'The expiry date field must be a date after or equal to issue date.']);
        }
        $this->assertSame(['2026-01-10', '2027-01-10'], [$certificate->fresh()?->issued_on?->toDateString(), $certificate->fresh()?->expires_on?->toDateString()]);

        $this->change($certificate, ['expires_on' => '2026-01-10'])->assertOk();
        $this->change($certificate, ['issued_on' => '2028-01-01', 'expires_on' => null])->assertOk()->assertJsonPath('data.expires_on', null);
        $this->change($certificate, ['issued_on' => null, 'expires_on' => '2020-01-01'])->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_a_change_touches_only_the_fields_sent_and_keeps_the_file_and_the_reminders()
    {
        $certificate = $this->certificate(['reference' => 'OLD', 'issued_on' => '2026-01-10', 'expires_on' => '2028-01-31']);
        $certificate->forceFill(['file_path' => 'companies/1/certificates/1/a.pdf', 'file_name' => 'iso.pdf', 'file_size' => 5])->save();
        $certificate->reminders()->forceCreate(['days_before' => 30, 'remind_on' => '2028-01-01', 'sent_at' => '2028-01-01 06:00:00']);

        $this->change($certificate, ['reference' => 'NEW'])
            ->assertOk()
            ->assertJsonPath('data.reference', 'NEW')
            ->assertJsonPath('data.issued_on', '2026-01-10')
            ->assertJsonPath('data.expires_on', '2028-01-31')
            ->assertJsonPath('data.file.name', 'iso.pdf');
        $this->assertSame([30 => '2028-01-01'], $this->remindersOf($certificate));
        $this->assertNotNull($certificate->reminders()->sole()->sent_at);

        // A new expiry date moves the reminder, which is then due again.
        $other = CertificateType::factory()->create();
        $response = $this->change($certificate, ['expires_on' => '2029-01-31', 'certificate_type_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('data.certificate_type.id', $other->id);
        $this->assertSame([30 => '2029-01-01'], $this->remindersOf($certificate));
        $this->assertNull($certificate->reminders()->sole()->sent_at);
        $this->assertSame('companies/1/certificates/1/a.pdf', $certificate->fresh()?->file_path);
        $this->assertSame($this->getJson(route('api.v1.certificates.show', $certificate), $this->headers)->json(), $response->json());

        $this->change($certificate, ['reference' => null])->assertOk()->assertJsonPath('data.reference', null);
    }

    public function test_sending_a_certificate_again_is_refused_when_it_has_a_number()
    {
        $body = $this->body(['reference' => 'C-1', 'expires_on' => '2029-01-14']);
        $this->add($body)->assertCreated();

        $this->add($body)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['reference' => 'This supplier already has a certificate of this type with this number and expiry date.']);

        // A renewed certificate often keeps its number, and another supplier or type may use the same one.
        $this->add([...$body, 'expires_on' => '2032-01-14'])->assertCreated();
        $this->add([...$body, 'certificate_type_id' => CertificateType::factory()->create()->id])->assertCreated();
        $this->add([...$body, 'supplier_id' => Supplier::factory()->create()->id])->assertCreated();

        $endless = $this->body(['reference' => 'C-2']);
        $this->add($endless)->assertCreated();
        $this->add($endless)->assertUnprocessable()->assertOnlyJsonValidationErrors(['reference']);

        // Without a number there is nothing to tell them apart by.
        $this->add($this->body())->assertCreated();
        $this->add($this->body())->assertCreated();
    }

    public function test_the_supplier_is_locked_before_looking_for_the_same_certificate_and_before_a_change()
    {
        $certificate = $this->certificate();

        $added = $this->queriesOf(fn () => $this->add($this->body(['reference' => 'C-1']))->assertCreated());
        $this->assertLessThan(
            $added->search(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_contains($sql, '"reference" =')),
            $this->supplierLock($added),
        );

        $changed = $this->queriesOf(fn () => $this->change($certificate, ['reference' => 'C-2'])->assertOk());
        $this->assertLessThan(
            $changed->search(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_contains($sql, 'for update')),
            $this->supplierLock($changed),
        );
        // One lock on the certificate, before its reminders, as in the app's form.
        $certificateLocks = $changed->filter(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_ends_with($sql, 'for update'));
        $this->assertCount(1, $certificateLocks);
        $this->assertLessThan($changed->search(fn (string $sql) => str_contains($sql, '"certificate_reminders"')), $certificateLocks->keys()->sole());
    }

    public function test_another_companys_or_an_unknown_record_is_never_reached()
    {
        $other = Company::factory()->create();
        [$foreignSupplier, $foreignType, $foreignCertificate] = app(CurrentCompany::class)->runAs($other, fn () => [
            Supplier::factory()->create(), CertificateType::factory()->create(), Certificate::factory()->create(['reference' => 'THEIRS']),
        ]);

        foreach ([$foreignSupplier->id, 999999, 'abc', null, '99999999999999999999999'] as $id) {
            $this->add($this->body(['supplier_id' => $id]))->assertUnprocessable()->assertOnlyJsonValidationErrors(['supplier_id']);
        }
        $this->add($this->body(['certificate_type_id' => $foreignType->id]))->assertUnprocessable()->assertOnlyJsonValidationErrors(['certificate_type_id']);
        $this->change($this->certificate(), ['certificate_type_id' => $foreignType->id])->assertUnprocessable();

        foreach ([$foreignCertificate->id, 999999, 'abc', '99999999999999999999999'] as $id) {
            $this->patchJson("/api/v1/certificates/{$id}", ['reference' => 'MINE'], $this->headers)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
        }
        $this->assertSame(['THEIRS'], app(CurrentCompany::class)->runAs($other, fn () => Certificate::query()->pluck('reference')->all()));
    }

    public function test_an_archived_suppliers_certificates_are_not_changed()
    {
        config(['app.debug' => false]);
        $this->supplier = Supplier::factory()->archived()->create();
        $certificate = $this->certificate(['reference' => 'OLD']);

        foreach ([$this->add($this->body()), $this->change($certificate, ['reference' => 'NEW']), $this->change($certificate, [])] as $response) {
            $response->assertConflict()->assertExactJson(['message' => 'This supplier is archived. Restore it in the app to make changes.']);
        }

        $this->assertSame(['OLD'], Certificate::query()->pluck('reference')->all());
    }

    public function test_a_certificate_deleted_meanwhile_is_not_found()
    {
        config(['app.debug' => false]);
        $certificate = $this->certificate();
        $deleted = false;
        DB::listen(function (QueryExecuted $query) use (&$deleted, $certificate): void {
            if (! $deleted && str_contains($query->sql, 'from "certificates"')) {
                $deleted = true;
                DB::table('certificates')->delete($certificate->id);
            }
        });

        $this->change($certificate, ['expires_on' => '2030-01-01'])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    /**
     * Laravel's "integer" takes "+2" for a number, and Eloquent then takes it for another value than 2.
     */
    public function test_a_type_id_sent_as_text_is_the_same_type()
    {
        $certificate = $this->certificate(['updated_at' => '2026-01-01 00:00:00']);
        $entries = AuditEntry::query()->count();

        foreach (["+{$this->type->id}", (string) $this->type->id] as $sameType) {
            $this->change($certificate, ['certificate_type_id' => $sameType])->assertOk()->assertJsonPath('data.certificate_type.id', $this->type->id);
        }
        $this->assertSame($entries, AuditEntry::query()->count());
        $this->assertSame('2026-01-01', $certificate->fresh()?->updated_at?->toDateString());

        $other = CertificateType::factory()->create();
        $this->change($certificate, ['certificate_type_id' => "+{$other->id}"])->assertOk()->assertJsonPath('data.certificate_type.id', $other->id);
        $this->assertSame([$this->type->id, $other->id], AuditEntry::query()->latest('id')->firstOrFail()->changes['certificate_type_id']);

        $added = $this->add($this->body(['certificate_type_id' => "+{$other->id}", 'supplier_id' => "+{$this->supplier->id}"]))
            ->assertCreated()
            ->assertJsonPath('data.certificate_type.id', $other->id)
            ->assertJsonPath('data.supplier.id', $this->supplier->id);
        $this->assertSame([null, $other->id], AuditEntry::query()->where('subject_type', Certificate::auditDefinition()->subjectType)->where('subject_id', $added->json('data.id'))->where('event', 'created')->sole()->changes['certificate_type_id']);
    }

    /**
     * Systems often send back everything they have read, also dates stored before a rule was tightened.
     */
    public function test_older_dates_that_todays_rules_refuse_block_no_other_change()
    {
        $wrongOrder = $this->certificate(['issued_on' => '2026-05-01', 'expires_on' => '2026-01-01']);
        $tooOld = $this->certificate(['issued_on' => '1899-01-01', 'expires_on' => '2030-01-01']);

        foreach ([[$wrongOrder, '2026-05-01', '2026-01-01'], [$tooOld, '1899-01-01', '2030-01-01']] as [$certificate, $issuedOn, $expiresOn]) {
            $this->change($certificate, ['issued_on' => $issuedOn])->assertOk();
            $this->change($certificate, ['expires_on' => $expiresOn])->assertOk();
            $this->change($certificate, ['issued_on' => $issuedOn, 'expires_on' => $expiresOn, 'reference' => 'NEW'])->assertOk()->assertJsonPath('data.reference', 'NEW');
        }

        // A date that really changes is checked against the other one.
        foreach ([['expires_on' => '2026-02-01'], ['issued_on' => '2026-02-01'], ['issued_on' => '2026-02-01', 'expires_on' => '2026-01-01']] as $dates) {
            $this->change($wrongOrder, $dates)->assertUnprocessable()->assertOnlyJsonValidationErrors(['expires_on']);
        }
        $this->change($tooOld, ['issued_on' => '1898-01-01'])->assertUnprocessable()->assertOnlyJsonValidationErrors(['issued_on']);
        $this->change($tooOld, ['expires_on' => '2031-01-01'])->assertOk()->assertJsonPath('data.issued_on', '1899-01-01');

        $this->change($tooOld, ['expires_on' => null])->assertOk()->assertJsonPath('data.issued_on', '1899-01-01');
        $this->change($wrongOrder, ['issued_on' => null])->assertOk()->assertJsonPath('data.expires_on', '2026-01-01');
    }

    public function test_emptying_the_expiry_date_removes_the_reminders_and_a_later_date_gets_none()
    {
        $id = $this->add($this->body(['expires_on' => '2029-01-14']))->assertCreated()->json('data.id');
        $certificate = Certificate::query()->findOrFail($id);
        $this->assertCount(2, $this->remindersOf($certificate));

        $this->change($certificate, ['expires_on' => null])->assertOk();
        $this->change($certificate, ['expires_on' => '2030-01-14'])->assertOk();

        $this->assertSame([], $this->remindersOf($certificate));
    }

    public function test_changes_are_recorded_under_the_api_client_and_an_unchanged_certificate_is_not()
    {
        $id = $this->add($this->body(['reference' => 'C-1', 'expires_on' => '2029-01-14']))->assertCreated()->json('data.id');
        $certificate = Certificate::query()->findOrFail($id);
        $before = $certificate->updated_at;

        $this->travel(5)->minutes();
        $this->change($certificate, [])->assertOk();
        $this->change($certificate, ['certificate_type_id' => $this->type->id, 'reference' => 'C-1', 'issued_on' => null, 'expires_on' => '2029-01-14'])->assertOk();
        $this->assertTrue($before?->equalTo($certificate->fresh()?->updated_at));

        $this->change($certificate, ['expires_on' => '2030-01-14'])->assertOk();

        $entries = AuditEntry::query()->where('subject_type', Certificate::auditDefinition()->subjectType)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        foreach ($entries as $entry) {
            $this->assertSame([AuditActor::API_CLIENT, $this->client->id], [$entry->actor_type, $entry->actor_api_client_id]);
        }
        $this->assertSame(['14', '60'], $entries[0]->changes['reminders'][1]);
        $this->assertSame(['expires_on'], array_keys($entries[1]->changes));
    }

    public function test_a_valid_certificate_ends_the_missing_certificate_warning()
    {
        $required = CertificateType::factory()->required()->create();
        $missing = fn () => $this->getJson(route('api.v1.missing-certificates.index'), $this->headers)->assertOk()->json('data.*.supplier.id');
        $this->assertSame([$this->supplier->id], $missing());

        $id = $this->add($this->body(['certificate_type_id' => $required->id, 'expires_on' => today()->addYear()->toDateString()]))->assertCreated()->json('data.id');
        $this->assertSame([], $missing());

        $this->change(Certificate::query()->findOrFail($id), ['expires_on' => today()->subDay()->toDateString()])->assertOk();
        $this->assertSame([$this->supplier->id], $missing());
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function body(array $fields = []): array
    {
        return ['supplier_id' => $this->supplier->id, 'certificate_type_id' => $this->type->id, ...$fields];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function certificate(array $attributes = []): Certificate
    {
        return Certificate::factory()->for($this->supplier)->for($this->type, 'type')->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function add(array $body): TestResponse
    {
        return $this->postJson(route('api.v1.certificates.store'), $body, $this->headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function change(Certificate $certificate, array $body): TestResponse
    {
        return $this->patchJson(route('api.v1.certificates.update', $certificate), $body, $this->headers);
    }

    /**
     * @return array<int, string> the day of each reminder by its days before expiry
     */
    private function remindersOf(Certificate $certificate): array
    {
        return $certificate->reminders()->orderBy('days_before')->get()
            ->mapWithKeys(fn (CertificateReminder $reminder) => [$reminder->days_before => $reminder->remind_on->toDateString()])->all();
    }

    /**
     * @return Collection<int, string>
     */
    private function queriesOf(callable $request): Collection
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->pluck('query')->values();
    }

    /**
     * @param  Collection<int, string>  $queries
     */
    private function supplierLock(Collection $queries): int
    {
        $lock = $queries->search(fn (string $sql) => str_contains($sql, 'from "suppliers"') && str_ends_with($sql, 'for no key update'));
        $this->assertIsInt($lock);

        return $lock;
    }
}
