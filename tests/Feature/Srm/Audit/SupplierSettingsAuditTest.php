<?php

namespace Tests\Feature\Srm\Audit;

use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Models\User;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\SupplierRating;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The supplier module's configuration in Administration: recorded, and seen by admins only (README "Audit log").
 */
class SupplierSettingsAuditTest extends TestCase
{
    use ReadsAuditEntries;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    public function test_a_new_companys_starting_lists_are_recorded_as_the_systems()
    {
        $company = Company::factory()->create();

        app(CurrentCompany::class)->runAs($company, function (): void {
            $entries = AuditEntry::query()->whereIn('subject_type', ['srm.contract_type', 'srm.rating_criterion'])->get();

            $this->assertCount(9, $entries);
            $this->assertSame(['system'], $entries->pluck('actor_type')->unique()->values()->all());
        });
    }

    public function test_lists_and_types_are_recorded_when_added_renamed_and_deleted()
    {
        $this->post(route('admin.categories.store'), ['name' => 'Steel'])->assertSessionHasNoErrors();
        $category = Category::sole();
        $this->put(route('admin.categories.update', $category), ['name' => 'Stainless steel'])->assertSessionHasNoErrors();
        $this->delete(route('admin.categories.destroy', $category))->assertRedirect();

        $this->assertSame([
            ['created', 'Steel', ['name' => [null, 'Steel']]],
            ['updated', 'Stainless steel', ['name' => ['Steel', 'Stainless steel']]],
            ['deleted', 'Stainless steel', null],
        ], $this->entriesOf('srm.category')->map(fn (AuditEntry $entry) => [$entry->event, $entry->subject_label, $entry->changes])->all());

        $this->post(route('admin.certificate-types.store'), ['name' => 'ISO 9001', 'is_required' => '1'])->assertSessionHasNoErrors();
        $this->assertEquals(['name' => [null, 'ISO 9001'], 'is_required' => [null, true]], $this->entriesOf('srm.certificate_type')->sole()->changes);

        $this->post(route('admin.contract-types.store'), ['name' => 'Lease'])->assertSessionHasNoErrors();
        $this->delete(route('admin.contract-types.destroy', ContractType::firstWhere('name', 'Lease')))->assertRedirect();
        $this->assertSame(['created', 'deleted'], $this->entriesOf('srm.contract_type')->where('subject_label', 'Lease')->pluck('event')->values()->all());
    }

    public function test_criteria_weights_retiring_and_restoring_are_recorded_and_recalculated_scores_are_not()
    {
        $criteria = RatingCriterion::query()->orderBy('id')->get();
        $quality = $criteria->firstWhere('name', 'Quality');
        $this->withoutAudit(function () use ($quality): void {
            $rating = SupplierRating::factory()->create();
            $rating->scores()->create(['rating_criterion_id' => $quality->id, 'score' => 4]);
        });
        $before = AuditEntry::query()->count();

        $this->put(route('admin.rating-criteria.weights.update'), ['weights' => $criteria->pluck('id')->combine([40, 30, 20, 10])->all()])->assertSessionHasNoErrors();

        $weights = AuditEntry::query()->where('id', '>', 0)->orderBy('id')->skip($before)->take(10)->get();
        $this->assertSame(['srm.rating_criterion'], $weights->pluck('subject_type')->unique()->values()->all(), 'Recalculated ratings and suppliers record nothing.');
        $this->assertSame(['weight' => [25, 40]], $weights->firstWhere('subject_id', $quality->id)?->changes);

        $this->delete(route('admin.rating-criteria.destroy', $quality))->assertRedirect();
        $this->post(route('admin.rating-criteria.restore', $quality))->assertRedirect();

        $events = $this->entriesOf('srm.rating_criterion')->where('subject_id', $quality->id)->pluck('event')->values()->all();
        $this->assertSame(['retired', 'restored'], array_slice($events, -2));
    }

    public function test_the_reminder_email_is_recorded_as_changed_without_the_address()
    {
        $this->put(route('admin.settings.update'), ['reminder_email' => 'procurement@example.com'])->assertSessionHasNoErrors();
        $this->put(route('admin.settings.update'), ['reminder_email' => 'procurement@example.com'])->assertSessionHasNoErrors();

        $entry = $this->entriesOf('srm.settings')->sole();
        $this->assertSame(['updated', $this->admin->id, ['reminder_email' => null]], [$entry->event, $entry->actor_user_id, $entry->changes]);
        $this->assertNotKept('procurement@');
    }

    public function test_only_admins_see_the_configuration_entries()
    {
        $this->post(route('admin.categories.store'), ['name' => 'Steel'])->assertSessionHasNoErrors();
        $this->put(route('admin.settings.update'), ['reminder_email' => 'procurement@example.com'])->assertSessionHasNoErrors();
        $types = ['srm.category', 'srm.settings'];

        $this->assertSame(2, AuditEntry::query()->visibleTo($this->admin)->whereIn('subject_type', $types)->count());
        $this->assertSame(0, AuditEntry::query()->visibleTo(User::factory()->buyer()->create())->whereIn('subject_type', $types)->count());
        $this->assertSame(0, AuditEntry::query()->visibleTo(User::factory()->create())->whereIn('subject_type', $types)->count());
    }
}
