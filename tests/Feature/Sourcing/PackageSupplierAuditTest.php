<?php

namespace Tests\Feature\Sourcing;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The suppliers on a package are recorded in the package's, the project's and the supplier's history
 * (README "Audit log"), and only people who can see the project see those entries, wherever they read them.
 */
class PackageSupplierAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Project $project;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->manager = User::factory()->create();
        $this->project = Project::factory()->withMember($this->manager, ProjectRole::ProjectManager)->create();
        $this->package = Package::factory()->for($this->project)->create();
        $this->actingAs($this->manager);
    }

    public function test_adding_changing_and_removing_a_supplier_is_recorded_with_its_name_and_without_the_note()
    {
        $supplier = Supplier::factory()->active()->create(['name' => 'Acme Oy']);

        $this->post($this->url('store'), ['supplier_id' => $supplier->id, 'status' => 'asked', 'note' => 'Secret price'])->assertSessionHasNoErrors();
        $candidate = PackageSupplier::query()->sole();
        $this->put($this->url('update', $candidate), ['status' => 'offer_received', 'note' => 'Secret price'])->assertSessionHasNoErrors();
        $this->delete($this->url('destroy', $candidate))->assertSessionHasNoErrors();

        $entries = AuditEntry::query()->where('subject_type', 'sourcing.package_supplier')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $entries->pluck('event')->all());
        $this->assertSame(['Acme Oy'], $entries->pluck('subject_label')->unique()->values()->all());
        $this->assertEquals(['supplier_id' => [null, $supplier->id], 'status' => [null, 'asked'], 'note' => null], $entries[0]->changes);
        $this->assertEquals(['status' => ['asked', 'offer_received']], $entries[1]->changes);

        foreach ($entries as $entry) {
            $this->assertSame(
                [$this->project->id, $this->package->id, $supplier->id],
                [$entry->getAttribute('project_id'), $entry->getAttribute('package_id'), $entry->getAttribute('supplier_id')],
            );
        }

        $this->assertSame(0, AuditEntry::query()->whereRaw("changes::text like '%Secret%'")->count());
        $this->assertSame('Removed', app(AuditTrail::class)->describe(collect([$entries[2]]))[0]['event']);
    }

    public function test_choosing_a_supplier_records_that_the_one_chosen_before_is_no_longer_chosen()
    {
        $first = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active()->create(['name' => 'First Oy']))->create(['status' => 'chosen']);
        $second = Supplier::factory()->active()->create(['name' => 'Second Oy']);

        $this->post($this->url('store'), ['supplier_id' => $second->id, 'status' => 'chosen'])->assertSessionHasNoErrors();

        $unchosen = AuditEntry::query()->where('subject_type', 'sourcing.package_supplier')->where('subject_id', $first->id)->where('event', 'updated')->sole();
        $this->assertEquals(['status' => ['chosen', 'offer_received']], $unchosen->changes);
        $this->assertSame('First Oy', $unchosen->subject_label);
        $this->assertSame([$this->project->id, $this->package->id], [$unchosen->getAttribute('project_id'), $unchosen->getAttribute('package_id')]);
    }

    public function test_only_people_who_can_see_the_project_see_its_supplier_entries_even_through_the_supplier()
    {
        $supplier = Supplier::factory()->active()->create();
        $this->post($this->url('store'), ['supplier_id' => $supplier->id, 'status' => 'asked'])->assertSessionHasNoErrors();
        $viewer = User::factory()->create();
        $this->project->members()->make(['role' => ProjectRole::Viewer])->user()->associate($viewer)->save();
        $outsider = User::factory()->buyer()->create();

        $supplierHistory = fn (User $user) => AuditEntry::query()->visibleTo($user)->where('supplier_id', $supplier->id)->where('subject_type', 'sourcing.package_supplier')->count();

        $this->assertSame(1, $supplierHistory($this->manager));
        $this->assertSame(1, $supplierHistory($viewer));
        $this->assertSame(1, $supplierHistory(User::factory()->admin()->create()));
        $this->assertSame(0, $supplierHistory($outsider));
    }

    private function url(string $action, ?PackageSupplier $candidate = null): string
    {
        return route("projects.packages.suppliers.{$action}", [$this->project, $this->package, ...($candidate ? [$candidate] : [])]);
    }
}
