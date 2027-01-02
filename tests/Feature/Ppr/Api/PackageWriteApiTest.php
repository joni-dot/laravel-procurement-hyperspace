<?php

namespace Tests\Feature\Ppr\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackage;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackageMilestones;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems change packages and their dates in the projects an admin picked (README "API for other systems").
 * Owners, buyers, notes, risk flags, closing, cancelling and moving a planned date stay decisions made in the app.
 */
class PackageWriteApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private const array FORBIDDEN_KEYS = [
        'notes' => 'Internal', 'owner_id' => 1, 'buyer_id' => 1, 'number' => 'X-1', 'parent_id' => null, 'project_id' => 1,
        'risk_flag_reason' => 'Strike', 'flagged' => true, 'finished' => true, 'milestones' => [], 'id' => 5, 'titel' => 'Typo',
    ];

    private Project $project;

    private ProjectCategory $electrical;

    private Package $package;

    private ApiClient $client;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-10 12:00:00');
        $this->setUpPassportKeys();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100']);
        $this->electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE', 'name' => 'Electrical']);
        $this->package = $this->addPackage('Main transformer');
        $this->client = $this->createApiClient([ProjectApiAccess::SCOPE, ProjectApiAccess::WRITE_SCOPE]);
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_without_a_token_or_with_one_scope_alone_nothing_is_saved()
    {
        $readOnly = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($readOnly, [$this->project->id]);

        foreach ([$this->packageUrl() => ['title' => 'Taken over'], $this->milestonesUrl() => $this->dates('Order placed', ['forecast_date' => '2027-05-01'])] as $url => $body) {
            $this->patchJson($url, $body)->assertUnauthorized();
            $this->patchJson($url, $body, ['Authorization' => 'Bearer '.$this->accessTokenFor($readOnly)])->assertForbidden();
            $this->patchJson($url, $body, ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, ProjectApiAccess::WRITE_SCOPE)])->assertForbidden();
        }

        $this->assertSame('Main transformer', $this->package->fresh()?->title);
        $this->assertSame(0, PackageMilestone::query()->count());
    }

    public function test_only_packages_of_picked_projects_are_found()
    {
        $notPicked = Project::factory()->withDefaultMilestones()->create();
        $hidden = $this->addPackage('Hidden', project: $notPicked, category: null);
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Package::factory()->create(['title' => 'Foreign']));

        foreach ([
            [$notPicked->id, $hidden->id], [$this->project->id, $hidden->id], [$this->project->id, $foreign->id],
            [$foreign->project_id, $foreign->id], [$this->project->id, 999999], [999999, $this->package->id],
        ] as [$project, $package]) {
            foreach (['', '/milestones'] as $suffix) {
                // Not found comes before any message about the fields, which could tell the package exists.
                $this->patchJson("/api/v1/projects/{$project}/packages/{$package}{$suffix}", ['title' => ''], $this->headers)
                    ->assertNotFound()
                    ->assertExactJson(['message' => 'Not found.']);
            }
        }
    }

    public function test_taking_the_project_away_stops_writes_at_once()
    {
        app(ProjectApiAccess::class)->replace($this->client, []);

        $this->patchJson($this->packageUrl(), ['title' => 'New'], $this->headers)->assertNotFound();
        $this->assertSame('Main transformer', $this->package->fresh()?->title);
    }

    public function test_a_change_touches_only_the_fields_sent_and_answers_like_reading()
    {
        $owner = User::factory()->create();
        $mechanical = ProjectCategory::factory()->for($this->project)->create(['code' => 'MEC']);
        $this->package->forceFill(['description' => 'Oil-filled', 'notes' => 'Internal', 'unit' => 'pcs', 'owner_id' => $owner->id])->save();

        $response = $this->patchJson($this->packageUrl(), [
            'title' => 'Transformer T1', 'status' => 'ordered', 'purchase_type' => 'equipment', 'quantity' => 2.125, 'category_id' => $mechanical->id,
        ], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.title', 'Transformer T1')
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.quantity', 2.125)
            ->assertJsonPath('data.category.code', 'MEC')
            ->assertJsonPath('data.description', 'Oil-filled')
            ->assertJsonPath('data.unit', 'pcs')
            // A number is never changed, also when it names the old category.
            ->assertJsonPath('data.number', $this->package->number);

        $this->assertSame($this->getJson($this->packageUrl(), $this->headers)->json(), $response->json());
        $saved = $this->package->fresh();
        $this->assertSame(['Internal', $owner->id], [$saved?->notes, $saved?->owner_id]);
    }

    public function test_null_empties_a_field_but_not_the_title_or_the_status()
    {
        $this->project->forceFill(['number_includes_category' => false])->save();
        $this->package->forceFill(['description' => 'Oil-filled', 'unit' => 'pcs', 'quantity' => '2', 'purchase_type' => 'equipment'])->save();

        $this->patchJson($this->packageUrl(), ['description' => null, 'unit' => '', 'quantity' => null, 'purchase_type' => null, 'category_id' => null], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.unit', null)
            ->assertJsonPath('data.quantity', null)
            ->assertJsonPath('data.purchase_type', null)
            ->assertJsonPath('data.category', null);
        $this->patchJson($this->packageUrl(), ['title' => null, 'status' => null], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['title', 'status']);
    }

    public function test_every_key_that_is_not_a_writable_field_is_refused_and_nothing_is_saved()
    {
        foreach (self::FORBIDDEN_KEYS as $key => $value) {
            $this->patchJson($this->packageUrl(), ['title' => 'New title', $key => $value], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key => "This field can't be set through the API."]);
        }
        $this->patchJson($this->milestonesUrl(), ['title' => 'New title'], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['title']);

        $this->assertSame('Main transformer', $this->package->fresh()?->title);
    }

    #[DataProvider('invalidFields')]
    public function test_a_field_with_a_wrong_value_is_refused(string $field, mixed $value)
    {
        $this->patchJson($this->packageUrl(), [$field => $value], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidFields(): array
    {
        return [
            'title too long' => ['title', str_repeat('a', 201)],
            'title as a list' => ['title', ['a']],
            'title as a number' => ['title', 5],
            'unknown status' => ['status', 'lost'],
            'status as a list' => ['status', ['ordered']],
            'unknown purchase type' => ['purchase_type', 'gift'],
            'quantity zero' => ['quantity', 0],
            'quantity below zero' => ['quantity', -1],
            'quantity with four decimals' => ['quantity', 1.2345],
            'quantity too large' => ['quantity', 100_000_000_000],
            'quantity as text' => ['quantity', 'two'],
            'quantity with a comma' => ['quantity', '2,5'],
            'quantity as a list' => ['quantity', [2]],
            'quantity as true' => ['quantity', true],
            'unit too long' => ['unit', str_repeat('a', 21)],
            'description too long' => ['description', str_repeat('a', 5001)],
            'category as text' => ['category_id', 'ELE'],
            'category beyond any id' => ['category_id', 1e30],
        ];
    }

    public function test_a_large_quantity_with_decimals_is_saved_exactly()
    {
        $this->patchJson($this->packageUrl(), ['quantity' => 99999999998.125], $this->headers)->assertOk();
        $this->assertSame('99999999998.125', $this->package->fresh()?->quantity);

        // Text is taken too, and means what it says: a dot is the decimal point, never a separator between thousands.
        $this->patchJson($this->packageUrl(), ['quantity' => '1.500'], $this->headers)->assertOk();
        $this->assertSame('1.500', $this->package->fresh()?->quantity);
    }

    public function test_the_category_must_be_the_projects_own_and_is_needed_when_the_number_shows_it()
    {
        $elsewhere = ProjectCategory::factory()->for(Project::factory())->create();
        $this->patchJson($this->packageUrl(), ['category_id' => $elsewhere->id], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['category_id']);

        $this->project->forceFill(['number_includes_category' => true])->save();
        $sub = $this->addPackage('Core', $this->package);
        $this->patchJson($this->packageUrl(), ['category_id' => null], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['category_id']);
        $this->patchJson($this->packageUrl($sub), ['category_id' => null], $this->headers)->assertOk();
    }

    /** The project can start showing the category in its numbers after packages were added without one. */
    public function test_a_missing_category_may_be_sent_back_as_it_is_but_an_existing_one_not_emptied()
    {
        $this->project->forceFill(['number_includes_category' => true])->save();
        $without = $this->addPackage('Cables', category: null);

        $this->patchJson($this->packageUrl($without), ['category_id' => null, 'title' => 'Power cables'], $this->headers)
            ->assertOk()->assertJsonPath('data.title', 'Power cables')->assertJsonPath('data.category', null);
        $this->patchJson($this->packageUrl(), ['category_id' => null, 'title' => 'New'], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['category_id' => 'Choose a category. It is part of the package number.']);
        $this->assertSame('Main transformer', $this->package->fresh()?->title);
    }

    public function test_the_reference_in_another_system_is_set_changed_and_emptied()
    {
        $this->addPackage('Pump')->forceFill(['external_reference' => 'PR-2'])->save();

        $this->patchJson($this->packageUrl(), ['external_reference' => 'PR-1'], $this->headers)->assertOk()->assertJsonPath('data.external_reference', 'PR-1');
        // Its own reference sent again is no clash.
        $this->patchJson($this->packageUrl(), ['external_reference' => 'PR-1', 'unit' => 'pcs'], $this->headers)->assertOk();
        foreach (['PR-2' => 'PR-2', 'too long' => str_repeat('a', 101), 'a number' => 7] as $reference) {
            $this->patchJson($this->packageUrl(), ['external_reference' => $reference], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['external_reference']);
        }
        $this->assertSame('PR-1', $this->package->fresh()?->external_reference);

        $this->patchJson($this->packageUrl(), ['external_reference' => null], $this->headers)->assertOk()->assertJsonPath('data.external_reference', null);
    }

    public function test_a_reference_taken_while_saving_is_refused_like_any_taken_reference()
    {
        $pump = $this->addPackage('Pump');
        Package::updating(function (Package $package) use ($pump): void {
            if ($package->is($this->package)) {
                Package::query()->whereKey($pump->id)->update(['external_reference' => 'PR-1']);
            }
        });

        $this->patchJson($this->packageUrl(), ['external_reference' => 'PR-1'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['external_reference' => 'Another package of this project already has this reference.']);
        $this->assertNull($this->package->fresh()?->external_reference);
    }

    public function test_closing_and_cancelling_stay_in_the_app()
    {
        foreach (['closed', 'cancelled'] as $status) {
            $this->patchJson($this->packageUrl(), ['status' => $status], $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['status' => 'A package is closed or cancelled only by a person, in the app.']);
        }

        $this->assertSame(PackageStatus::Draft, $this->package->fresh()?->status);
    }

    public function test_a_finished_package_and_those_below_it_are_not_changed()
    {
        config(['app.debug' => false]);
        $sub = $this->addPackage('Core', $this->package);
        $below = $this->addPackage('Bolts', $sub);

        foreach ([PackageStatus::Closed, PackageStatus::Cancelled] as $status) {
            $this->package->forceFill(['status' => $status])->save();

            foreach ([$this->package, $below] as $finished) {
                $this->patchJson($this->packageUrl($finished), ['status' => 'ordered'], $this->headers)
                    ->assertConflict()
                    ->assertExactJson(['message' => 'This package is finished: it, or a package above it, is closed or cancelled. Open it again in the app to make changes.']);
                $this->patchJson($this->milestonesUrl($finished), $this->dates('Order placed', ['actual_date' => '2027-03-01']), $this->headers)->assertConflict();
            }
        }

        $this->assertSame([PackageStatus::Cancelled, PackageStatus::Draft], [$this->package->fresh()?->status, $below->fresh()?->status]);
        $this->assertSame(0, PackageMilestone::query()->count());
    }

    public function test_dates_are_changed_field_by_field()
    {
        $this->fillIn('Order placed', ['planned_date' => '2027-04-01', 'forecast_date' => '2027-04-10', 'lead_days' => 30]);
        $this->fillIn('Required on site', ['planned_date' => '2027-06-01', 'forecast_date' => '2027-06-02']);
        $siteId = $this->milestoneId('Required on site');

        $response = $this->patchJson($this->milestonesUrl(), ['milestones' => [
            ['milestone_id' => $this->milestoneId('Order placed'), 'actual_date' => '2027-03-09', 'forecast_date' => null],
            // A missing planned date may be filled in.
            ['milestone_id' => $this->milestoneId('Specification ready'), 'planned_date' => '2027-02-01'],
        ]], $this->headers)->assertOk();

        $this->assertSame($this->getJson($this->packageUrl(), $this->headers)->json(), $response->json());
        $milestones = collect($response->json('data.milestones'))->keyBy('milestone_id');
        $order = $milestones[$this->milestoneId('Order placed')];
        $this->assertSame(['2027-04-01', null, '2027-03-09', 30], [$order['planned_date'], $order['forecast_date'], $order['actual_date'], $order['lead_days']]);
        $this->assertSame('2027-02-01', $milestones[$this->milestoneId('Specification ready')]['planned_date']);
        $this->assertSame('2027-06-02', $milestones[$siteId]['forecast_date'], 'A milestone left out keeps its dates.');
    }

    public function test_a_planned_date_that_is_set_is_not_moved_or_cleared()
    {
        $this->fillIn('Order placed', ['planned_date' => '2027-04-01']);

        foreach (['2027-05-01', null] as $planned) {
            $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['planned_date' => $planned, 'forecast_date' => '2027-05-01']), $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['milestones.0.planned_date' => 'A planned date that is set can be changed only in the app, by a project manager.']);
        }
        $this->assertNull(PackageMilestone::query()->sole()->forecast_date, 'Nothing is saved when one field is refused.');

        // The same date again is no change, so a system may send everything it knows.
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['planned_date' => '2027-04-01', 'forecast_date' => '2027-05-01']), $this->headers)->assertOk();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('invalidDates')]
    public function test_a_wrong_date_or_lead_time_is_refused(array $values, string $field)
    {
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', $values), $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(["milestones.0{$field}"]);
        $this->assertSame(0, PackageMilestone::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidDates(): array
    {
        return [
            'another date form' => [['forecast_date' => '1.5.2027'], '.forecast_date'],
            'no such day' => [['forecast_date' => '2027-02-30'], '.forecast_date'],
            'a date as a number' => [['forecast_date' => 20270501], '.forecast_date'],
            'a date as a list' => [['forecast_date' => ['2027-05-01']], '.forecast_date'],
            'too early' => [['planned_date' => '1999-12-31'], '.planned_date'],
            'done in the future' => [['actual_date' => '2027-03-12'], '.actual_date'],
            'lead time below zero' => [['lead_days' => -1], '.lead_days'],
            'lead time too long' => [['lead_days' => 3651], '.lead_days'],
            'lead time with decimals' => [['lead_days' => 1.5], '.lead_days'],
            'a field the app works out' => [['due_date' => '2027-05-01'], ''],
        ];
    }

    public function test_milestones_must_be_the_projects_own_each_once()
    {
        $elsewhere = Project::factory()->withDefaultMilestones()->create()->milestones()->firstOrFail();
        $id = $this->milestoneId('Order placed');

        $this->patchJson($this->milestonesUrl(), ['milestones' => [['milestone_id' => $elsewhere->id, 'lead_days' => 3]]], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['milestones.0.milestone_id']);
        $this->patchJson($this->milestonesUrl(), ['milestones' => [['lead_days' => 3]]], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['milestones.0.milestone_id']);
        $this->patchJson($this->milestonesUrl(), ['milestones' => [['milestone_id' => $id], ['milestone_id' => $id]]], $this->headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['milestones.1.milestone_id']);

        foreach (['all', ['a' => ['milestone_id' => $id]], ['x'], null, array_fill(0, 101, ['milestone_id' => $id])] as $milestones) {
            $this->patchJson($this->milestonesUrl(), ['milestones' => $milestones], $this->headers)->assertUnprocessable();
        }
    }

    /** In the app a lead time of the first milestone is dropped; a system is told instead. */
    public function test_the_first_milestone_has_no_lead_time()
    {
        $this->patchJson($this->milestonesUrl(), ['milestones' => [['milestone_id' => $this->project->milestones()->firstOrFail()->id, 'lead_days' => 5]]], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['milestones.0.lead_days' => 'The first milestone has no lead time: it counts from the milestone before.']);
    }

    /** Laravel's integer rule reads true as 1, which would be saved as a real lead time or category. */
    public function test_true_is_not_a_number()
    {
        $message = 'Send a number, not true or false.';

        $this->patchJson($this->packageUrl(), ['category_id' => true], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['category_id' => $message]);
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['lead_days' => true]), $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['milestones.0.lead_days' => $message]);
        $this->patchJson($this->milestonesUrl(), ['milestones' => [['milestone_id' => true]]], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['milestones.0.milestone_id' => $message]);
    }

    /** Laravel's integer rule takes "+2" too, which the model would see as another value than 2. */
    public function test_an_id_sent_as_text_is_the_same_id()
    {
        Queue::fake();
        $mechanical = ProjectCategory::factory()->for($this->project)->create(['code' => 'MEC']);
        $before = $this->package->fresh()?->updated_at;
        $last = (int) AuditEntry::query()->max('id');
        $this->travel(1)->hours();

        foreach (["+{$this->electrical->id}", " {$this->electrical->id} "] as $same) {
            $this->patchJson($this->packageUrl(), ['category_id' => $same], $this->headers)->assertOk()->assertJsonPath('data.category.id', $this->electrical->id);
        }
        Queue::assertNotPushed(CheckProjectRisks::class);
        $this->assertEquals($before, $this->package->fresh()?->updated_at);
        $this->assertSame(0, AuditEntry::query()->where('id', '>', $last)->count());

        $this->patchJson($this->packageUrl(), ['category_id' => "+{$mechanical->id}"], $this->headers)->assertOk()->assertJsonPath('data.category.id', $mechanical->id);
        $this->assertSame(['category_id' => [$this->electrical->id, $mechanical->id]], AuditEntry::query()->where('id', '>', $last)->sole()->changes);
    }

    /** A project manager can move a milestone with a lead time to the front; the value stays stored and GET shows it. */
    public function test_a_lead_time_left_on_the_first_milestone_may_be_sent_back_as_it_is()
    {
        $first = $this->project->milestones()->firstOrFail();
        PackageMilestone::factory()->for($this->package)->for($first)->create(['planned_date' => '2027-02-01', 'lead_days' => 7]);
        $change = ['milestone_id' => $first->id, 'forecast_date' => '2027-03-20', 'lead_days' => 7];

        $this->patchJson($this->milestonesUrl(), ['milestones' => [$change]], $this->headers)
            ->assertOk()->assertJsonPath('data.milestones.0.forecast_date', '2027-03-20')->assertJsonPath('data.milestones.0.lead_days', 7);
        $this->patchJson($this->milestonesUrl(), ['milestones' => [[...$change, 'lead_days' => 8]]], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['milestones.0.lead_days']);
        $this->patchJson($this->milestonesUrl(), ['milestones' => [[...$change, 'lead_days' => null]]], $this->headers)
            ->assertOk()->assertJsonPath('data.milestones.0.lead_days', null);
    }

    /** The fields are checked before the package is locked, so someone may remove one of these in between. */
    public function test_a_category_or_milestone_removed_after_the_check_is_refused_like_an_unknown_one()
    {
        $category = ProjectCategory::factory()->for($this->project)->create();
        $milestoneId = $this->milestoneId('Order placed');
        $category->delete();
        $this->project->milestones()->whereKey($milestoneId)->delete();

        foreach ([
            'category_id' => fn () => app(ChangeOpenPackage::class)->handle($this->package, ['category_id' => $category->id]),
            'milestones.0.milestone_id' => fn () => app(ChangeOpenPackageMilestones::class)->handle($this->package, [['milestone_id' => $milestoneId, 'lead_days' => 3]]),
        ] as $field => $change) {
            try {
                $change();
                $this->fail("{$field} was not refused.");
            } catch (ValidationException $exception) {
                $this->assertSame([$field], array_keys($exception->errors()));
            }
        }
    }

    public function test_a_real_change_queues_one_risk_check_and_counts_as_an_update_and_no_change_does_neither()
    {
        Queue::fake();
        $before = $this->package->fresh()?->updated_at;
        $this->travel(1)->hours();

        $this->patchJson($this->packageUrl(), ['title' => 'Main transformer'], $this->headers)->assertOk();
        $this->patchJson($this->packageUrl(), [], $this->headers)->assertOk();
        $this->patchJson($this->milestonesUrl(), ['milestones' => []], $this->headers)->assertOk();
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['forecast_date' => null]), $this->headers)->assertOk();
        Queue::assertNotPushed(CheckProjectRisks::class);
        $this->assertEquals($before, $this->package->fresh()?->updated_at);

        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['forecast_date' => '2027-05-01']), $this->headers)->assertOk();
        // Nobody in the app made the change, so nobody is left out of the notifications.
        Queue::assertPushed(CheckProjectRisks::class, fn (CheckProjectRisks $job) => $job->projectId === $this->project->id
            && $job->changedById === null && $job->savedPackageIds === [$this->package->id]);
        $this->assertTrue($this->package->fresh()?->updated_at?->isAfter($before));

        $this->patchJson($this->packageUrl(), ['status' => 'ordered'], $this->headers)->assertOk();
        Queue::assertPushed(CheckProjectRisks::class, 2);
    }

    /** Moving a milestone locks the project and then the milestones, so here the project comes first too. */
    public function test_saving_dates_locks_the_project_then_the_package_then_the_milestones()
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['forecast_date' => '2027-05-01']), $this->headers)->assertOk();
        DB::disableQueryLog();

        $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/ for (update|share|key share)$/', $sql) === 1));
        $this->assertCount(3, $locks);
        $this->assertMatchesRegularExpression('/from "projects" .* for key share$/', $locks[0]);
        $this->assertMatchesRegularExpression('/from "packages" .* for update$/', $locks[1]);
        $this->assertMatchesRegularExpression('/from "project_milestones" .* for share$/', $locks[2]);
    }

    public function test_the_audit_log_names_the_api_client()
    {
        $last = (int) AuditEntry::query()->max('id');
        $this->patchJson($this->packageUrl(), ['status' => 'ordered', 'description' => 'Secret text'], $this->headers)->assertOk();
        $this->patchJson($this->milestonesUrl(), $this->dates('Order placed', ['actual_date' => '2027-03-01']), $this->headers)->assertOk();

        $entries = AuditEntry::query()->where('id', '>', $last)->orderBy('id')->get();
        $this->assertSame(['ppr.package', 'ppr.package_milestone'], $entries->pluck('subject_type')->all());
        foreach ($entries as $entry) {
            $this->assertSame([AuditActor::API_CLIENT, null, $this->client->id], [$entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id]);
            $this->assertStringNotContainsString('Secret text', (string) json_encode($entry->changes));
        }
    }

    /** Someone with the edit form open must see the API's change before saving over it. */
    public function test_an_open_edit_form_is_outdated_after_an_api_change()
    {
        $admin = User::factory()->admin()->create();
        $edit = route('projects.packages.edit', [$this->project, $this->package]);
        $version = $this->actingAs($admin)->get($edit)->assertOk()->viewData('page')['props']['formVersion'];

        $this->patchJson($this->packageUrl(), ['status' => 'ordered'], $this->headers)->assertOk();

        $this->actingAs($admin)->from($edit)->put(route('projects.packages.update', [$this->project, $this->package]), [
            'title' => 'Mine', 'status' => 'draft', 'category_id' => $this->electrical->id, 'form_version' => $version,
        ])->assertSessionHasErrors('form_version');
        $this->assertSame(['Main transformer', PackageStatus::Ordered], [$this->package->fresh()?->title, $this->package->fresh()?->status]);
    }

    public function test_fields_in_the_address_are_refused_and_what_was_sent_is_never_logged()
    {
        $log = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('api')->andReturn($log);

        $this->patchJson($this->packageUrl().'?title=Query', [], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['title']);
        $this->patchJson($this->packageUrl(), ['title' => 'Body title'], $this->headers)->assertOk();

        $log->shouldHaveReceived('info')->twice();
        $log->shouldNotHaveReceived('info', [Mockery::any(), Mockery::on(fn (array $context) => str_contains((string) json_encode($context), 'Query')
            || str_contains((string) json_encode($context), 'Body title'))]);
    }

    public function test_a_body_that_is_not_a_json_object_is_refused()
    {
        foreach (['{"title": "New",', '"title"', '[1]', 'title=New'] as $body) {
            $this->call('PATCH', $this->packageUrl(), [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
            ], $body)->assertUnprocessable();
        }
        $this->assertSame('Main transformer', $this->package->fresh()?->title);
    }

    /** PHP reads a form's fields out of the body, so nothing is left of it and the change would seem made. */
    public function test_fields_sent_as_a_form_are_refused()
    {
        foreach (['multipart/form-data; boundary=x', 'application/x-www-form-urlencoded'] as $type) {
            $this->call('PATCH', $this->packageUrl(), ['status' => 'ordered'], [], [], [
                'CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
            ])->assertUnprocessable()->assertOnlyJsonValidationErrors(['body' => 'The body must be a JSON object.']);
        }
    }

    /** The fields are checked before the package is locked, so a person may choose its first category in between. */
    public function test_a_first_category_chosen_after_the_check_is_not_emptied_when_the_number_shows_it()
    {
        $this->project->forceFill(['number_includes_category' => true])->save();
        $asChecked = $this->addPackage('Cables', category: null);
        $sub = $this->addPackage('Drum', $asChecked, category: null);
        foreach ([$asChecked, $sub] as $package) {
            Package::query()->whereKey($package->id)->update(['category_id' => $this->electrical->id]);
        }

        try {
            app(ChangeOpenPackage::class)->handle($asChecked, ['category_id' => null, 'title' => 'New']);
            $this->fail('The category was emptied.');
        } catch (ValidationException $exception) {
            $this->assertSame(['category_id' => ['Choose a category. It is part of the package number.']], $exception->errors());
        }
        $this->assertSame([$this->electrical->id, 'Cables'], [$asChecked->fresh()?->category_id, $asChecked->fresh()?->title]);

        // Only a main package's number shows it, and only when the project says so.
        app(ChangeOpenPackage::class)->handle($sub, ['category_id' => null]);
        $this->assertNull($sub->fresh()?->category_id);
        $this->project->forceFill(['number_includes_category' => false])->save();
        app(ChangeOpenPackage::class)->handle($asChecked, ['category_id' => null]);
        $this->assertNull($asChecked->fresh()?->category_id);
    }

    /** Laravel's validator spells out everything in a list it checks, so a megabyte of junk would cost seconds. */
    public function test_junk_in_a_milestone_never_reaches_the_validators()
    {
        $junk = array_fill_keys(array_map(fn (int $number) => "junk{$number}", range(1, 500)), 1);
        $order = $this->milestoneId('Order placed');
        $sizes = [];
        app('validator')->resolver(function (Translator $translator, array $data, mixed ...$rest) use (&$sizes): Validator {
            $sizes[] = count($data, COUNT_RECURSIVE);

            return new Validator($translator, $data, ...$rest);
        });

        foreach ([
            'milestones.0' => ['milestones' => [['milestone_id' => $order, ...$junk]]],
            'milestones.0.milestone_id' => ['milestones' => [['milestone_id' => $junk]]],
            'milestones.0.forecast_date' => ['milestones' => [['milestone_id' => $order, 'forecast_date' => $junk]]],
            'junk1' => $junk,
        ] as $field => $body) {
            $this->patchJson($this->milestonesUrl(), $body, $this->headers)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->assertNotEmpty($sizes);
        $this->assertLessThan(20, max($sizes));
    }

    private function addPackage(string $title, ?Package $parent = null, ?Project $project = null, ProjectCategory|false|null $category = false): Package
    {
        return app(CreatePackage::class)->handle(($project ?? $this->project)->fresh(), $title, $category === false ? $this->electrical : $category, $parent);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function fillIn(string $milestone, array $values): void
    {
        PackageMilestone::factory()->for($this->package)->for($this->project->milestones()->where('name', $milestone)->firstOrFail())->create($values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{milestones: list<array<string, mixed>>}
     */
    private function dates(string $milestone, array $values): array
    {
        return ['milestones' => [['milestone_id' => $this->milestoneId($milestone), ...$values]]];
    }

    private function milestoneId(string $name): int
    {
        return (int) $this->project->milestones()->where('name', $name)->firstOrFail()->id;
    }

    private function packageUrl(?Package $package = null): string
    {
        return "/api/v1/projects/{$this->project->id}/packages/".($package ?? $this->package)->id;
    }

    private function milestonesUrl(?Package $package = null): string
    {
        return $this->packageUrl($package).'/milestones';
    }
}
