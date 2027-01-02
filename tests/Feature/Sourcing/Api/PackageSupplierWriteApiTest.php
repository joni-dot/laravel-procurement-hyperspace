<?php

namespace Tests\Feature\Sourcing\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems, such as a tendering tool, add suppliers to the packages of picked projects and change where each
 * stands (README "API for other systems"). The note stays in the app, and only people take a supplier off a package.
 */
class PackageSupplierWriteApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private const array SCOPES = [ProjectApiAccess::SCOPE, ProjectApiAccess::WRITE_SCOPE, SrmApiScopes::SUPPLIERS_READ];

    private Project $project;

    private Package $package;

    private Supplier $supplier;

    private ApiClient $client;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo('2027-03-10 12:00:00');
        $this->setUpPassportKeys();
        $this->project = Project::factory()->create();
        $this->package = $this->addPackage('Main transformer');
        $this->supplier = Supplier::factory()->active()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->client = $this->clientWith(self::SCOPES);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_without_a_token_or_with_a_scope_missing_nothing_is_saved()
    {
        $entry = $this->entry(QuoteStatus::Asked);
        $other = Supplier::factory()->active()->create();
        $headers = [[]];

        foreach (self::SCOPES as $missing) {
            $scopes = array_values(array_diff(self::SCOPES, [$missing]));
            $headers[] = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, implode(' ', $scopes))];
        }
        $headers[] = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->clientWith([ProjectApiAccess::SCOPE, SrmApiScopes::SUPPLIERS_READ]))];

        foreach ($headers as $index => $each) {
            $status = $index === 0 ? 401 : 403;
            $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $other->id], $each)->assertStatus($status);
            $this->patchJson($this->url($entry), ['status' => 'chosen'], $each)->assertStatus($status);
        }

        $this->assertSame([QuoteStatus::Asked], PackageSupplier::query()->pluck('status')->all());
    }

    public function test_only_picked_projects_and_their_own_entries_are_found()
    {
        $notPicked = Project::factory()->create();
        $hidden = PackageSupplier::factory()->for(Package::factory()->for($notPicked))->create();
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => PackageSupplier::factory()->create());
        $foreignProjectId = app(CurrentCompany::class)->runAs($foreign->company, fn () => $foreign->package->project_id);

        foreach ([[$notPicked->id, $hidden->id], [$this->project->id, $hidden->id], [$this->project->id, $foreign->id], [$foreignProjectId, $foreign->id], [$this->project->id, 999999]] as [$project, $entry]) {
            // Not found comes before any message about the body or its fields, which could tell the entry exists.
            foreach (['{"status": "won"}', '{x', '[1]', 'null'] as $body) {
                $this->call('PATCH', "/api/v1/projects/{$project}/package-suppliers/{$entry}", [], [], [], [
                    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
                ], $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            }
        }
        foreach ([$notPicked->id, $foreignProjectId, 999999] as $project) {
            $this->postJson("/api/v1/projects/{$project}/package-suppliers", ['package_id' => $hidden->package_id, 'supplier_id' => $this->supplier->id], $this->headers)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
        }

        $this->assertSame(QuoteStatus::Asked, $hidden->fresh()?->status);
    }

    public function test_taking_the_project_away_stops_writes_at_once()
    {
        $entry = $this->entry(QuoteStatus::Asked);
        app(ProjectApiAccess::class)->replace($this->client, []);

        $this->patchJson($this->url($entry), ['status' => 'declined'], $this->headers)->assertNotFound();
        $this->assertSame(QuoteStatus::Asked, $entry->fresh()?->status);
    }

    public function test_a_supplier_is_added_and_the_answer_is_the_row_the_list_shows()
    {
        $response = $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id], $this->headers)->assertCreated();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame($this->listed(), [$response->json('data')]);
        $this->assertSame(['asked', 'S-1001'], [$response->json('data.status'), $response->json('data.supplier.supplier_number')]);
        $this->assertNull(PackageSupplier::query()->sole()->note);
    }

    public function test_a_supplier_can_be_added_with_any_status()
    {
        foreach (QuoteStatus::cases() as $status) {
            $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => Supplier::factory()->active()->create()->id, 'status' => $status->value], $this->headers)
                ->assertCreated()
                ->assertJsonPath('data.status', $status->value);
        }
    }

    public function test_a_change_answers_with_the_row_the_list_shows_and_keeps_the_note()
    {
        $entry = $this->entry(QuoteStatus::Asked, 'Internal: call first');
        $this->travel(1)->hours();

        foreach (QuoteStatus::cases() as $status) {
            $response = $this->patchJson($this->url($entry), ['status' => $status->value], $this->headers)
                ->assertOk()
                ->assertJsonPath('data.status', $status->value);
            $this->assertSame(['data' => $this->listed()[0]], $response->json());
        }

        $this->assertSame('Internal: call first', $entry->fresh()?->note);
    }

    /** As when a person saves a note after this request looked the entry up, and before it saves. */
    public function test_a_note_written_between_the_read_and_the_save_is_kept()
    {
        $entry = $this->entry(QuoteStatus::Asked, 'Old note');
        $this->justBeforeThePackageIsLocked(fn () => DB::table('package_suppliers')->where('id', $entry->id)->update(['note' => 'Written meanwhile', 'status' => 'declined']));

        $this->patchJson($this->url($entry), ['status' => 'offer_received'], $this->headers)->assertOk();

        $this->assertSame(['Written meanwhile', QuoteStatus::OfferReceived], [$entry->fresh()?->note, $entry->fresh()?->status]);
    }

    public function test_choosing_counts_from_the_status_at_the_save_not_the_one_read_before()
    {
        $entry = $this->entry(QuoteStatus::Chosen);
        $this->justBeforeThePackageIsLocked(fn () => DB::table('package_suppliers')->where('id', $entry->id)->update(['status' => 'offer_received']));

        $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk();

        $this->assertSame(QuoteStatus::Chosen, $entry->fresh()?->status);
        Queue::assertPushed(CheckProjectRisks::class, 1);
    }

    public function test_the_note_is_never_read()
    {
        $chosenBefore = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active())->chosen()->create(['note' => 'Internal: cheapest by far']);
        $entry = $this->entry(QuoteStatus::Asked, 'Internal: slow to answer');

        DB::enableQueryLog();
        $answers = [
            $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk(),
            $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => Supplier::factory()->active()->create()->id, 'status' => 'chosen'], $this->headers)->assertCreated(),
        ];
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, '"package_suppliers"'));

        $this->assertGreaterThan(4, $queries->count());
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^select \*|note/', $sql);
        }
        foreach ($answers as $answer) {
            $this->assertStringNotContainsStringIgnoringCase('internal', (string) $answer->getContent());
        }
        $this->assertSame('Internal: cheapest by far', $chosenBefore->fresh()?->note);
    }

    public function test_choosing_a_supplier_moves_the_one_chosen_before_back_to_offer_received()
    {
        $first = $this->entry(QuoteStatus::Chosen);
        $second = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active())->create();
        $elsewhere = PackageSupplier::factory()->for($this->addPackage('Cables'))->for($this->supplier)->chosen()->create();

        $this->patchJson($this->url($second), ['status' => 'chosen'], $this->headers)->assertOk();
        $this->assertSame([QuoteStatus::OfferReceived, QuoteStatus::Chosen, QuoteStatus::Chosen], [$first->fresh()?->status, $second->fresh()?->status, $elsewhere->fresh()?->status]);

        $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => Supplier::factory()->active()->create()->id, 'status' => 'chosen'], $this->headers)->assertCreated();
        $this->assertSame(QuoteStatus::OfferReceived, $second->fresh()?->status);
    }

    public function test_archived_blocked_and_unknown_suppliers_are_not_added()
    {
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Supplier::factory()->active()->create());

        foreach ([
            'Archived suppliers cannot be added.' => Supplier::factory()->active()->archived()->create()->id,
            'Blocked suppliers cannot be added.' => Supplier::factory()->create(['status' => SupplierStatus::Blocked])->id,
            // The same answer as for a supplier that doesn't exist, so nothing about the other company shows.
            'Choose a supplier from the list.' => $theirs->id,
        ] as $message => $supplierId) {
            $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $supplierId], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['supplier_id' => $message]);
        }
        $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => 999999], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_id' => 'Choose a supplier from the list.']);

        $this->assertSame(0, PackageSupplier::query()->count());
    }

    public function test_a_supplier_archived_or_blocked_since_cannot_become_the_chosen_one()
    {
        $entry = $this->entry(QuoteStatus::Asked);

        foreach (['Archived suppliers cannot be chosen.' => ['archived_at' => now()], 'Blocked suppliers cannot be chosen.' => ['archived_at' => null, 'status' => SupplierStatus::Blocked]] as $message => $state) {
            $this->supplier->forceFill($state)->save();
            $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['status' => $message]);
        }

        // Its other steps can still be recorded, and one already chosen keeps its place.
        $this->patchJson($this->url($entry), ['status' => 'declined'], $this->headers)->assertOk();
        $entry->forceFill(['status' => QuoteStatus::Chosen])->save();
        $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk();
    }

    public function test_sending_the_same_supplier_again_is_refused()
    {
        $body = ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id, 'status' => 'offer_received'];
        $this->postJson($this->url(), $body, $this->headers)->assertCreated();
        $this->postJson($this->url(), $body, $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_id' => 'This supplier is already on the package.']);

        // The same supplier on another package is another entry.
        $this->postJson($this->url(), [...$body, 'package_id' => $this->addPackage('Cables')->id], $this->headers)->assertCreated();
        $this->assertSame(2, PackageSupplier::query()->count());
    }

    public function test_the_same_supplier_added_by_someone_else_in_the_same_moment_is_refused()
    {
        $this->justBeforeThePackageIsLocked(fn () => $this->entry(QuoteStatus::Asked));

        $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_id' => 'This supplier is already on the package.']);
    }

    /** As when a person archives or blocks the supplier while the request runs: the supplier is checked under the lock. */
    public function test_a_supplier_archived_or_blocked_during_the_request_is_not_added_or_chosen()
    {
        $entry = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active())->chosen()->create();
        $this->justBeforeThePackageIsLocked(function () use ($entry): void {
            DB::table('suppliers')->whereIn('id', [$this->supplier->id, $entry->supplier_id])->update(['archived_at' => now()]);
            // Another choice moved it back, so choosing it again is a new choice.
            DB::table('package_suppliers')->where('id', $entry->id)->update(['status' => 'offer_received']);
        });

        $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['status' => 'Archived suppliers cannot be chosen.']);

        $this->justBeforeThePackageIsLocked(fn () => DB::table('suppliers')->where('id', $this->supplier->id)->update(['status' => 'blocked']));
        $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['supplier_id' => 'Blocked suppliers cannot be added.']);
    }

    /** Without the lock, someone could still archive or block the supplier between the check and the save. */
    public function test_the_supplier_stays_locked_from_the_check_to_the_save()
    {
        $entry = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active())->create();

        foreach ([
            fn () => $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id], $this->headers)->assertCreated(),
            fn () => $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk(),
        ] as $write) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $write();
            $reads = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "suppliers"'));

            $this->assertCount(1, $reads);
            $this->assertStringEndsWith('for share', (string) $reads->first());
        }
    }

    public function test_an_entry_removed_during_the_request_is_not_found()
    {
        foreach ([['status' => 'chosen'], ['status' => 'declined'], []] as $body) {
            $entry = $this->entry(QuoteStatus::Chosen);
            $this->justBeforeThePackageIsLocked(fn () => DB::table('package_suppliers')->where('id', $entry->id)->delete());

            $this->patchJson($this->url($entry), $body, $this->headers)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
            // The refused request rolled the removal back with everything else; for the next round it is really gone.
            $entry->delete();
        }

        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    /** Laravel's integer rule reads true as 1, which could be a real package or supplier. */
    public function test_true_is_not_an_id()
    {
        $this->postJson($this->url(), ['package_id' => true, 'supplier_id' => true], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['package_id' => 'Send a number, not true or false.', 'supplier_id' => 'Send a number, not true or false.']);
    }

    public function test_the_package_must_be_the_projects_own()
    {
        $elsewhere = Package::factory()->create();
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Package::factory()->create());

        foreach ([$elsewhere->id, $foreign->id, 999999] as $packageId) {
            $this->postJson($this->url(), ['package_id' => $packageId, 'supplier_id' => $this->supplier->id], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['package_id' => 'This package is not part of the project.']);
        }
        $this->assertSame(0, PackageSupplier::query()->count());
    }

    public function test_the_suppliers_of_a_finished_package_are_not_changed()
    {
        config(['app.debug' => false]);
        $below = $this->addPackage('Core', $this->package);
        $entries = [$this->entry(QuoteStatus::Asked), PackageSupplier::factory()->for($below)->for($this->supplier)->create()];
        $other = Supplier::factory()->active()->create();

        foreach ([PackageStatus::Closed, PackageStatus::Cancelled] as $status) {
            $this->package->forceFill(['status' => $status])->save();

            foreach ($entries as $entry) {
                $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)
                    ->assertConflict()
                    ->assertExactJson(['message' => 'This package is finished: it, or a package above it, is closed or cancelled. Open it again in the app to make changes.']);
                $this->postJson($this->url(), ['package_id' => $entry->package_id, 'supplier_id' => $other->id], $this->headers)->assertConflict();
            }
        }

        $this->assertSame([QuoteStatus::Asked, QuoteStatus::Asked], PackageSupplier::query()->pluck('status')->all());
        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    public function test_every_key_that_is_not_a_writable_field_is_refused_and_nothing_is_saved()
    {
        $entry = $this->entry(QuoteStatus::Asked, 'Internal');
        $add = ['package_id' => $this->package->id, 'supplier_id' => Supplier::factory()->active()->create()->id];

        foreach (['note' => 'Cheapest', 'id' => 5, 'company_id' => 1, 'supplier' => ['id' => 1], 'created_at' => '2027-01-01', 'statuss' => 'asked'] as $key => $value) {
            $this->postJson($this->url(), [...$add, $key => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key => "This field can't be set through the API."]);
            $this->patchJson($this->url($entry), ['status' => 'declined', $key => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key => "This field can't be set through the API."]);
        }
        // An entry stays with its package and supplier.
        foreach ($add as $key => $value) {
            $this->patchJson($this->url($entry), ['status' => 'declined', $key => $value], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors([$key]);
        }

        $saved = PackageSupplier::query()->sole();
        $this->assertSame([QuoteStatus::Asked, 'Internal'], [$saved->status, $saved->note]);
    }

    #[DataProvider('invalidFields')]
    public function test_a_field_with_a_wrong_value_is_refused(string $field, mixed $value)
    {
        $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $this->supplier->id, $field => $value], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors([$field]);

        if ($field === 'status') {
            $this->patchJson($this->url($this->entry(QuoteStatus::Asked)), ['status' => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['status' => 'Choose a quote status from the list.']);
        }
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidFields(): array
    {
        return [
            'unknown status' => ['status', 'won'],
            'status empty' => ['status', null],
            'status as empty text' => ['status', ''],
            'status as a list' => ['status', ['chosen']],
            'status as a number' => ['status', 1],
            'package empty' => ['package_id', null],
            'package as text' => ['package_id', 'P100-1'],
            'package as a list' => ['package_id', [1]],
            'package below any id' => ['package_id', 0],
            'package beyond any id' => ['package_id', 1e30],
            'supplier empty' => ['supplier_id', null],
            'supplier as text' => ['supplier_id', 'S-1001'],
            'supplier as a list' => ['supplier_id', [1]],
            'supplier below any id' => ['supplier_id', -1],
            'supplier beyond any id' => ['supplier_id', 1e30],
        ];
    }

    public function test_a_risk_check_is_queued_only_when_the_chosen_supplier_changes()
    {
        $entry = $this->entry(QuoteStatus::Asked);
        $changes = [['offer_received', false], ['chosen', true], ['chosen', false], ['declined', true], ['asked', false]];

        foreach ($changes as [$status, $checks]) {
            $this->assertRiskChecked($checks, fn () => $this->patchJson($this->url($entry), ['status' => $status], $this->headers)->assertOk());
        }
        foreach (QuoteStatus::cases() as $status) {
            $body = ['package_id' => $this->package->id, 'supplier_id' => Supplier::factory()->active()->create()->id, 'status' => $status->value];
            $this->assertRiskChecked($status === QuoteStatus::Chosen, fn () => $this->postJson($this->url(), $body, $this->headers)->assertCreated());
        }
    }

    public function test_a_change_that_changes_nothing_leaves_no_trace()
    {
        foreach ([QuoteStatus::OfferReceived, QuoteStatus::Chosen] as $status) {
            $entry = PackageSupplier::factory()->for($this->package)->for(Supplier::factory()->active())->create(['status' => $status]);
            $before = $entry->fresh()?->updated_at;
            $last = (int) AuditEntry::query()->max('id');
            $this->travel(1)->hours();

            foreach ([['status' => $status->value], []] as $body) {
                $this->patchJson($this->url($entry), $body, $this->headers)
                    ->assertOk()
                    ->assertJsonPath('data.status', $status->value)
                    ->assertJsonPath('data.updated_at', $before?->toIso8601String());
            }

            $this->assertEquals($before, $entry->fresh()?->updated_at);
            $this->assertSame($last, (int) AuditEntry::query()->max('id'));
        }
        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    public function test_the_audit_log_names_the_api_client_also_for_the_supplier_moved_back()
    {
        $chosenBefore = $this->entry(QuoteStatus::Chosen, 'Internal');
        $supplier = Supplier::factory()->active()->create();
        $last = (int) AuditEntry::query()->max('id');
        $added = $this->postJson($this->url(), ['package_id' => $this->package->id, 'supplier_id' => $supplier->id], $this->headers)->assertCreated()->json('data.id');
        $this->patchJson("{$this->url()}/{$added}", ['status' => 'chosen'], $this->headers)->assertOk();

        $entries = AuditEntry::query()->where('id', '>', $last)->orderBy('id')->get();
        $this->assertSame([['created', $added], ['updated', $chosenBefore->id], ['updated', $added]], $entries->map(fn (AuditEntry $entry) => [$entry->event, $entry->subject_id])->all());
        foreach ($entries as $entry) {
            $this->assertSame(
                ['sourcing.package_supplier', AuditActor::API_CLIENT, null, $this->client->id, $this->project->id, $this->package->id],
                [$entry->subject_type, $entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id, $entry->project_id, $entry->package_id],
            );
        }
        $this->assertSame('Example Fasteners Ltd', $entries[1]->subject_label);
    }

    public function test_fields_in_the_address_are_refused_and_what_was_sent_is_never_logged()
    {
        $log = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('api')->andReturn($log);
        $entry = $this->entry(QuoteStatus::Asked);

        $this->patchJson($this->url($entry).'?status=chosen', [], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['status']);
        $this->patchJson($this->url($entry), ['status' => 'declined'], $this->headers)->assertOk();

        $log->shouldHaveReceived('info')->twice();
        $log->shouldNotHaveReceived('info', [Mockery::any(), Mockery::on(fn (array $context) => preg_match('/chosen|declined/', (string) json_encode($context)) === 1)]);
    }

    public function test_a_supplier_is_never_taken_off_a_package()
    {
        $entry = $this->entry(QuoteStatus::Asked);

        $this->deleteJson($this->url($entry), [], $this->headers)->assertMethodNotAllowed();
        $this->assertModelExists($entry);
    }

    /** Other suppliers and packages must not make a write slower. */
    public function test_a_write_uses_the_same_number_of_queries_however_many_suppliers_there_are()
    {
        $entry = $this->entry(QuoteStatus::Asked);
        $this->patchJson($this->url($entry), ['status' => 'offer_received'], $this->headers)->assertOk();

        $few = $this->countQueries(fn () => $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk());
        $entry->forceFill(['status' => QuoteStatus::OfferReceived])->save();
        PackageSupplier::factory()->count(20)->for($this->package)->create();
        $many = $this->countQueries(fn () => $this->patchJson($this->url($entry), ['status' => 'chosen'], $this->headers)->assertOk());

        $this->assertSame($few, $many);
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /** Runs the change as if another request had made it after this one's checks and before its save. */
    private function justBeforeThePackageIsLocked(callable $change): void
    {
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done, $change): void {
            if (! $done && str_contains($sql, '"packages"') && str_contains($sql, 'for update')) {
                $done = true;
                $change();
            }
        });
    }

    private function assertRiskChecked(bool $expected, callable $request): void
    {
        Queue::fake();
        $request();
        Queue::assertPushed(CheckProjectRisks::class, $expected ? 1 : 0);

        foreach (Queue::pushed(CheckProjectRisks::class) as $job) {
            // Nobody in the app made the change, so nobody is left out of the notifications.
            $this->assertSame([$this->project->id, null, [$this->package->id]], [$job->projectId, $job->changedById, $job->savedPackageIds]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listed(): array
    {
        return $this->getJson($this->url(), $this->headers)->assertOk()->json('data');
    }

    private function entry(QuoteStatus $status, ?string $note = null): PackageSupplier
    {
        return PackageSupplier::factory()->for($this->package)->for($this->supplier)->create(['status' => $status, 'note' => $note]);
    }

    private function addPackage(string $title, ?Package $parent = null): Package
    {
        return app(CreatePackage::class)->handle($this->project->fresh(), $title, null, $parent);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function clientWith(array $scopes): ApiClient
    {
        $client = $this->createApiClient($scopes);
        app(ProjectApiAccess::class)->replace($client, [$this->project->id]);

        return $client;
    }

    private function url(?PackageSupplier $entry = null): string
    {
        return "/api/v1/projects/{$this->project->id}/package-suppliers".($entry === null ? '' : "/{$entry->id}");
    }
}
