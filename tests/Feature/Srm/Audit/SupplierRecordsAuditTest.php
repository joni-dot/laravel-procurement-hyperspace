<?php

namespace Tests\Feature\Srm\Audit;

use App\Models\User;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Certificates, ratings and spend: each save is one entry on the supplier's history (README "Audit log").
 */
class SupplierRecordsAuditTest extends TestCase
{
    use ReadsAuditEntries;
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = $this->withoutAudit(fn () => Supplier::factory()->create());
        $this->actingAs(User::factory()->buyer()->create());
    }

    public function test_a_certificate_records_its_type_dates_file_name_and_reminder_days_but_not_where_the_file_is()
    {
        Storage::fake('local');
        $type = $this->withoutAudit(fn () => CertificateType::factory()->create(['name' => 'ISO 9001']));

        $this->post(route('suppliers.certificates.store', $this->supplier), [
            'certificate_type_id' => $type->id,
            'reference' => 'QMS-123',
            'expires_on' => today()->addDays(100)->toDateString(),
            'reminder_days' => [60, 14],
            'file' => UploadedFile::fake()->create('iso-9001.pdf', 200, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $certificate = Certificate::sole();

        $entry = $this->entriesOf('srm.certificate')->sole();
        $this->assertSame(['ISO 9001', $this->supplier->id, null], [$entry->subject_label, $entry->getAttribute('supplier_id'), $entry->getAttribute('contract_id')]);
        $this->assertEquals([
            'certificate_type_id' => [null, $type->id],
            'reference' => [null, 'QMS-123'],
            'expires_on' => [null, today()->addDays(100)->toDateString()],
            'file_name' => [null, 'iso-9001.pdf'],
            'reminders' => [null, ['14', '60']],
        ], $entry->changes);
        $this->assertNotKept((string) $certificate->file_path);

        $this->delete(route('suppliers.certificates.destroy', [$this->supplier, $certificate]))->assertRedirect();
        $this->assertSame(['created', 'deleted'], $this->entriesOf('srm.certificate')->pluck('event')->all());
    }

    public function test_a_rating_records_its_scores_by_name_but_neither_its_comment_nor_the_worked_out_score()
    {
        $this->post(route('suppliers.ratings.store', $this->supplier), [
            'rated_on' => today()->toDateString(),
            'comment' => 'Solid quarter.',
            'scores' => RatingCriterion::query()->orderBy('id')->pluck('id')->combine([5, 4, 4, 2])->all(),
        ])->assertSessionHasNoErrors();
        $rating = SupplierRating::sole();

        $entry = $this->entriesOf('srm.supplier_rating')->sole();
        $this->assertSame($this->supplier->id, $entry->getAttribute('supplier_id'));
        $this->assertEquals([
            'rated_on' => [null, today()->toDateString()],
            'scores' => [null, ['Delivery: 4', 'Price: 4', 'Quality: 5', 'Service: 2']],
            'comment' => null,
        ], $entry->changes);
        $this->assertNotKept('Solid quarter');
        $this->assertCount(0, $this->entriesOf('srm.supplier'), 'The latest score is worked out, not recorded.');

        $this->delete(route('suppliers.ratings.destroy', [$this->supplier, $rating]))->assertRedirect();
        $this->assertSame('deleted', $this->entriesOf('srm.supplier_rating')->last()?->event);
    }

    public function test_saving_a_years_spend_again_records_the_change()
    {
        $year = (int) today()->format('Y') - 1;

        $this->post(route('suppliers.spend.store', $this->supplier), ['year' => $year, 'amount' => '1000.50', 'currency_code' => 'EUR'])->assertSessionHasNoErrors();
        $this->post(route('suppliers.spend.store', $this->supplier), ['year' => $year, 'amount' => '2500', 'currency_code' => 'EUR'])->assertSessionHasNoErrors();
        $this->delete(route('suppliers.spend.destroy', [$this->supplier, SupplierSpend::sole()]))->assertRedirect();

        [$created, $updated, $deleted] = $this->entriesOf('srm.spend')->all();
        $this->assertEquals(['year' => [null, $year], 'amount' => [null, '1000.50'], 'currency_code' => [null, 'EUR']], $created->changes);
        $this->assertSame(['amount' => ['1000.50', '2500']], $updated->changes);
        $this->assertSame(['deleted', (string) $year, $this->supplier->id], [$deleted->event, $deleted->subject_label, $deleted->getAttribute('supplier_id')]);
    }
}
