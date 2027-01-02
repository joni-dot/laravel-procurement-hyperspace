<?php

namespace Tests\Feature\Srm\Certificates;

use App\Models\Membership;
use App\Models\User;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    private const string OTHER_TYPE = 'Choose a PDF, JPG or PNG file.';

    private Supplier $supplier;

    private CertificateType $type;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->supplier = Supplier::factory()->create();
        $this->type = CertificateType::factory()->create(['name' => 'ISO 9001']);
        $this->actingAs(User::factory()->buyer()->create());
    }

    public function test_a_certificate_with_a_file_and_reminders_can_be_added()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('iso-9001.pdf', 200, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $certificate = Certificate::sole();

        $this->assertSame('iso-9001.pdf', $certificate->file_name);
        $this->assertStringStartsWith("companies/{$this->company->id}/certificates/{$this->supplier->id}/", (string) $certificate->file_path);
        Storage::disk('local')->assertExists((string) $certificate->file_path);

        $this->assertEqualsCanonicalizing(
            [today()->addDays(40)->toDateString(), today()->addDays(86)->toDateString()],
            $certificate->reminders->map(fn ($reminder) => $reminder->remind_on->toDateString())->all(),
        );
    }

    public function test_the_supplier_page_sends_dates_as_plain_dates()
    {
        Certificate::factory()->for($this->supplier)->for($this->type, 'type')->create([
            'issued_on' => '2025-05-01',
            'expires_on' => '2027-05-01',
        ]);

        $this->get(route('suppliers.show', $this->supplier))
            ->assertInertia(fn ($page) => $page
                ->where('supplier.certificates.0.issued_on', '2025-05-01')
                ->where('supplier.certificates.0.expires_on', '2027-05-01')
            );
    }

    public function test_a_file_that_is_not_really_a_pdf_is_rejected()
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, '<html><script>alert(1)</script></html>');

        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => new UploadedFile($path, 'harmless.pdf', 'application/pdf', null, true),
        ])->assertSessionHasErrors(['file' => 'This file is damaged or could not be opened. Check that it opens on your computer, then upload it again.']);

        $this->assertSame(0, Certificate::count());
    }

    public function test_files_that_are_too_big_or_of_other_types_are_rejected()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('huge.pdf', 10 * 1024 + 1, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
        ])->assertSessionHasErrors('file');
    }

    public function test_the_file_name_must_end_in_an_allowed_extension_too()
    {
        // The file is later downloaded under its name, so the name must match an allowed type, not only the content.
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('certificate.html', 10, 'application/pdf'),
        ])->assertSessionHasErrors(['file' => self::OTHER_TYPE]);

        $this->assertSame(0, Certificate::count());
    }

    /**
     * Named the way the Add certificate dialog's hint names them, which are fewer than a document's.
     *
     * @return array<string, array{string, string}>
     */
    public static function filesOfOtherTypes(): array
    {
        return [
            'a picture of another type' => ['logo.svg', 'image/svg+xml'],
            'a Word file, which documents take but certificates don\'t' => ['certificate.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'a file without an extension' => ['certificate', 'application/pdf'],
        ];
    }

    #[DataProvider('filesOfOtherTypes')]
    public function test_a_file_of_a_type_that_is_not_allowed_is_told_which_types_are(string $name, string $mimeType)
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create($name, 10, $mimeType),
        ])->assertSessionHasErrors(['file' => self::OTHER_TYPE]);

        $this->assertSame(0, Certificate::count());
    }

    public function test_the_file_name_is_kept_readable_and_keeps_its_extension()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create("iso\u{202E}9001\u{0007}.pdf", 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('iso9001.pdf', Certificate::sole()->file_name);
    }

    public function test_input_is_validated()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            'certificate_type_id' => 999,
            'issued_on' => '2026-05-01',
            'expires_on' => '2026-04-01',
            'reminder_days' => [0, 400, 30, 30, 20, 10],
        ])->assertSessionHasErrors(['certificate_type_id', 'expires_on', 'reminder_days', 'reminder_days.0', 'reminder_days.1', 'reminder_days.2']);
    }

    public function test_replacing_the_file_removes_the_old_one()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('old.pdf', 10, 'application/pdf'),
        ]);
        $certificate = Certificate::sole();
        $oldPath = (string) $certificate->file_path;

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('new.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists((string) $certificate->refresh()->file_path);
        $this->assertSame('new.pdf', $certificate->file_name);
    }

    public function test_saving_without_changes_keeps_reminders_that_were_already_sent()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), $this->validInput());
        $certificate = Certificate::sole();
        $certificate->reminders()->where('days_before', 60)->update(['sent_at' => now()]);

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), [
            ...$this->validInput(),
            'reference' => 'Changed',
        ]);

        $this->assertNotNull($certificate->reminders()->where('days_before', 60)->value('sent_at'));
    }

    public function test_a_new_expiry_date_reschedules_the_reminders()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), $this->validInput());
        $certificate = Certificate::sole();
        $certificate->reminders()->update(['sent_at' => now()]);

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), [
            ...$this->validInput(),
            'expires_on' => today()->addDays(400)->toDateString(),
            'reminder_days' => [30],
        ]);

        $reminder = $certificate->reminders()->sole();
        $this->assertSame(30, $reminder->days_before);
        $this->assertSame(today()->addDays(370)->toDateString(), $reminder->remind_on->toDateString());
        $this->assertNull($reminder->sent_at);
    }

    /**
     * The API changes the certificate first and its reminders second. When the form did it the other way round, two
     * saves at once waited for each other until the database ended one of them.
     */
    public function test_a_change_locks_the_certificate_before_its_reminders()
    {
        $certificate = Certificate::factory()->for($this->supplier)->for($this->type, 'type')->create();
        $queries = collect();
        DB::listen(fn (QueryExecuted $query) => $queries->push($query->sql));

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), $this->validInput())->assertSessionHasNoErrors();

        $lock = $queries->search(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_ends_with($sql, 'for update'));
        $this->assertNotFalse($lock);
        $this->assertLessThan($queries->search(fn (string $sql) => str_contains($sql, '"certificate_reminders"')), $lock);
    }

    public function test_a_change_is_saved_over_the_certificate_as_it_is_now()
    {
        $certificate = Certificate::factory()->for($this->supplier)->for($this->type, 'type')->create(['expires_on' => '2030-01-31']);
        $this->afterTheCertificateIsRead(fn () => DB::table('certificates')->where('id', $certificate->id)->update(['expires_on' => '2031-01-31']));

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), [
            ...$this->validInput(), 'issued_on' => null, 'expires_on' => '2030-01-31', 'reminder_days' => [30],
        ])->assertSessionHasNoErrors();

        // The dates on the certificate and the day of its reminder belong together.
        $this->assertSame('2030-01-31', $certificate->fresh()?->expires_on?->toDateString());
        $this->assertSame('2030-01-01', $certificate->reminders()->sole()->remind_on->toDateString());
    }

    public function test_a_certificate_deleted_meanwhile_is_not_saved_and_its_new_file_is_removed()
    {
        $certificate = Certificate::factory()->for($this->supplier)->for($this->type, 'type')->create();
        $this->afterTheCertificateIsRead(fn () => DB::table('certificates')->delete($certificate->id));

        $this->put(route('suppliers.certificates.update', [$this->supplier, $certificate]), [
            ...$this->validInput(), 'file' => UploadedFile::fake()->create('new.pdf', 10, 'application/pdf'),
        ])->assertNotFound();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function afterTheCertificateIsRead(callable $change): void
    {
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $change): void {
            if (! $changed && str_contains($query->sql, 'from "certificates"')) {
                $changed = true;
                $change();
            }
        });
    }

    /** Another system may have sent the same certificate a moment ago, or the person pressed Save twice. */
    public function test_a_certificate_the_supplier_already_has_is_not_added_again()
    {
        $add = fn (array $changes = []) => $this->post(route('suppliers.certificates.store', $this->supplier), [...$this->validInput(), ...$changes]);
        $add()->assertSessionHasNoErrors();

        $add(['file' => UploadedFile::fake()->create('iso-9001.pdf', 200, 'application/pdf')])
            ->assertSessionHasErrors(['reference' => 'This supplier already has a certificate of this type with this number and expiry date.']);
        $this->assertSame(1, Certificate::count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // A renewed certificate often keeps its number, and without a number nothing tells two apart.
        $add(['expires_on' => today()->addYears(3)->toDateString()])->assertSessionHasNoErrors();
        $add(['certificate_type_id' => CertificateType::factory()->create()->id])->assertSessionHasNoErrors();
        $add(['reference' => ''])->assertSessionHasNoErrors();
        $add(['reference' => ''])->assertSessionHasNoErrors();
        $this->assertSame(5, Certificate::count());

        // Changing one that is there is no second one.
        $this->put(route('suppliers.certificates.update', [$this->supplier, Certificate::query()->oldest('id')->firstOrFail()]), $this->validInput())
            ->assertSessionHasNoErrors();
    }

    /** The API locks the supplier too, so of a person and a system adding the same one, the second sees the first's. */
    public function test_the_supplier_is_locked_before_looking_for_the_same_certificate()
    {
        DB::enableQueryLog();
        $this->post(route('suppliers.certificates.store', $this->supplier), $this->validInput())->assertSessionHasNoErrors();
        $queries = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();

        $lock = $queries->search(fn (string $sql) => str_contains($sql, 'from "suppliers"') && str_ends_with($sql, 'for no key update'));
        $look = $queries->search(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_contains($sql, '"reference" ='));
        $this->assertIsInt($lock);
        $this->assertIsInt($look);
        $this->assertLessThan($look, $lock);
    }

    public function test_certificates_without_an_expiry_date_have_no_reminders()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'expires_on' => null,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, Certificate::sole()->reminders()->count());
    }

    public function test_deleting_a_certificate_removes_its_file_and_reminders()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('cert.pdf', 10, 'application/pdf'),
        ]);
        $certificate = Certificate::sole();

        $this->delete(route('suppliers.certificates.destroy', [$this->supplier, $certificate]));

        $this->assertModelMissing($certificate);
        Storage::disk('local')->assertMissing((string) $certificate->file_path);
        $this->assertDatabaseCount('certificate_reminders', 0);
    }

    public function test_any_signed_in_user_can_download_the_file_as_an_attachment()
    {
        $this->post(route('suppliers.certificates.store', $this->supplier), [
            ...$this->validInput(),
            'file' => UploadedFile::fake()->create('iso 9001.pdf', 10, 'application/pdf'),
        ]);
        $certificate = Certificate::sole();

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.certificates.download', [$this->supplier, $certificate]))
            ->assertOk()
            ->assertDownload('iso 9001.pdf')
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_files_cannot_be_downloaded_by_guests_or_through_another_supplier()
    {
        $certificate = Certificate::factory()->for($this->supplier)->create(['file_path' => 'certificates/x.pdf', 'file_name' => 'x.pdf']);

        $this->get(route('suppliers.certificates.download', [Supplier::factory()->create(), $certificate]))->assertNotFound();

        auth()->logout();
        $this->get(route('suppliers.certificates.download', [$this->supplier, $certificate]))->assertRedirect(route('login'));
    }

    /**
     * The Add certificate dialog says where this supplier's reminders go: to the responsible buyer while they are
     * active in the company, as SendCertificateReminders decides, else to the reminder email in Supplier settings.
     */
    public function test_the_supplier_page_tells_editors_whether_the_responsible_buyer_gets_the_reminders()
    {
        $leftTheCompany = User::factory()->buyer()->create();
        Membership::query()->where('user_id', $leftTheCompany->id)->update(['deactivated_at' => now()]);

        $cases = [
            'no responsible buyer' => [null, false],
            'an active responsible buyer' => [User::factory()->buyer()->create()->id, true],
            'a deactivated account' => [User::factory()->buyer()->deactivated()->create()->id, false],
            'a membership that ended' => [$leftTheCompany->id, false],
        ];

        foreach ($cases as $case => [$responsibleUserId, $getsReminders]) {
            $this->supplier->update(['responsible_user_id' => $responsibleUserId]);

            $this->assertSame($getsReminders, $this->get(route('suppliers.show', $this->supplier))->inertiaProps('supplier.responsible_buyer_gets_reminders'), $case);
        }
    }

    public function test_viewers_are_not_told_whether_the_responsible_buyer_is_still_active()
    {
        $this->supplier->update(['responsible_user_id' => User::factory()->buyer()->deactivated()->create()->id]);

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.show', $this->supplier))
            ->assertInertia(fn ($page) => $page->where('supplier.responsible_buyer_gets_reminders', null));
    }

    public function test_viewers_cannot_add_certificates()
    {
        $this->actingAs(User::factory()->create())
            ->post(route('suppliers.certificates.store', $this->supplier), $this->validInput())
            ->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function validInput(): array
    {
        return [
            'certificate_type_id' => $this->type->id,
            'reference' => 'QMS-123',
            'issued_on' => today()->subYear()->toDateString(),
            'expires_on' => today()->addDays(100)->toDateString(),
            'reminder_days' => [60, 14],
        ];
    }
}
