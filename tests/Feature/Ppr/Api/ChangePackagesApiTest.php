<?php

namespace Tests\Feature\Ppr\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Ppr\Actions\Packages\ChangeOpenPackages;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Actions\Projects\UnassignMemberFromPackages;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Models\ProjectMember;
use Closure;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Another system changes many packages in one request: all of them or none, by the rules of the writes that change one
 * (PackageWriteApiTest).
 */
class ChangePackagesApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Project $project;

    private ProjectCategory $electrical;

    private Package $transformer;

    private Package $pump;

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
        $this->transformer = $this->addPackage('Main transformer');
        $this->pump = $this->addPackage('Pump');
        $this->client = $this->createApiClient([ProjectApiAccess::SCOPE, ProjectApiAccess::WRITE_SCOPE]);
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_without_a_token_or_with_one_scope_alone_nothing_is_saved()
    {
        $readOnly = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($readOnly, [$this->project->id]);
        $body = ['packages' => [['id' => $this->pump->id, 'title' => 'Taken over']]];

        $this->patchJson($this->url(), $body)->assertUnauthorized();
        $this->patchJson($this->url(), $body, ['Authorization' => 'Bearer '.$this->accessTokenFor($readOnly)])->assertForbidden();
        $this->patchJson($this->url(), $body, ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, ProjectApiAccess::WRITE_SCOPE)])->assertForbidden();

        $this->assertSame('Pump', $this->pump->fresh()?->title);
    }

    public function test_a_project_that_was_not_picked_is_not_found_whatever_the_body()
    {
        $notPicked = Project::factory()->create();
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Project::factory()->create());

        foreach ([$notPicked->id, $foreign->id, 999999] as $project) {
            foreach (['{}', '{"packages": [{"id": 1, "title": ""}]}', '{"packages": ', '[1]'] as $body) {
                $this->sendRaw("/api/v1/projects/{$project}/packages", $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            }
        }
        $this->sendRaw($this->url(), '{"packages": ')->assertUnprocessable()->assertOnlyJsonValidationErrors(['body']);
    }

    public function test_it_shares_the_limit_of_the_other_package_requests()
    {
        $this->assertContains('throttle:api-packages', Route::getRoutes()->getByName('api.v1.projects.packages.update-many')?->gatherMiddleware() ?? []);
    }

    public function test_each_package_gets_only_what_was_sent_for_it_and_the_answer_is_like_reading_them()
    {
        $this->transformer->update(['description' => 'Oil-filled', 'notes' => 'Internal']);
        $this->fillIn($this->pump, 'Order placed', ['planned_date' => '2027-04-01', 'lead_days' => 30]);
        $untouched = $this->addPackage('Untouched');
        $order = $this->milestoneId('Order placed');

        $response = $this->change([
            ['id' => $this->pump->id, 'milestones' => [['milestone_id' => $order, 'forecast_date' => '2027-04-10'], ['milestone_id' => $this->milestoneId('Specification ready'), 'planned_date' => '2027-02-01']]],
            ['id' => $this->transformer->id, 'title' => 'Transformer T1', 'status' => 'ordered', 'quantity' => 99999999998.125, 'unit' => 'pcs', 'external_reference' => 'PR-1',
                'milestones' => [['milestone_id' => $order, 'actual_date' => '2027-03-09']]],
        ])->assertOk();

        $this->assertSame(['data', 'as_of'], array_keys($response->json()));
        $this->assertSame('2027-03-10', $response->json('as_of'));
        $this->assertSame([$this->pump->id, $this->transformer->id], $response->json('data.*.id'), 'In the order sent.');
        foreach ($response->json('data') as $package) {
            $this->assertSame($this->getJson($this->url()."/{$package['id']}", $this->headers)->json('data'), $package);
        }

        $transformer = $this->transformer->fresh();
        $this->assertSame(
            ['Transformer T1', PackageStatus::Ordered, '99999999998.125', 'PR-1', 'Oil-filled', 'Internal'],
            [$transformer?->title, $transformer?->status, $transformer?->quantity, $transformer?->external_reference, $transformer?->description, $transformer?->notes],
        );
        $pumpOrder = collect($response->json('data.0.milestones'))->firstWhere('milestone_id', $order);
        $this->assertSame(['2027-04-01', '2027-04-10', 30], [$pumpOrder['planned_date'], $pumpOrder['forecast_date'], $pumpOrder['lead_days']]);
        $this->assertSame('Untouched', $untouched->fresh()?->title);
    }

    public function test_an_empty_request_changes_nothing()
    {
        Queue::fake();

        foreach ([[], ['packages' => []]] as $body) {
            $this->patchJson($this->url(), $body, $this->headers)->assertOk()->assertExactJson(['data' => [], 'as_of' => '2027-03-10']);
        }
        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    public function test_one_wrong_row_refuses_everything_and_the_errors_name_the_row()
    {
        Queue::fake();

        $this->change([
            ['id' => $this->transformer->id, 'title' => 'New', 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'forecast_date' => '2027-05-01']]],
            ['id' => $this->pump->id, 'title' => '', 'milestones' => [['milestone_id' => $this->milestoneId('Order placed')], ['milestone_id' => 0, 'lead_days' => -1]]],
        ])->assertUnprocessable()->assertOnlyJsonValidationErrors([
            'packages.1.title', 'packages.1.milestones.1.milestone_id', 'packages.1.milestones.1.lead_days',
        ]);

        $this->assertNothingSaved();
        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('wrongFields')]
    public function test_a_field_is_refused_with_the_message_of_the_write_that_changes_one_package(array $fields)
    {
        $single = $this->patchJson($this->url()."/{$this->pump->id}", $fields, $this->headers)->assertUnprocessable()->json('errors');

        $this->assertSame(
            collect($single)->mapWithKeys(fn (array $messages, string $field) => ["packages.0.{$field}" => $messages])->all(),
            $this->change([['id' => $this->pump->id, ...$fields]])->assertUnprocessable()->json('errors'),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function wrongFields(): array
    {
        return [
            'empty title and status' => [['title' => null, 'status' => null]],
            'title too long' => [['title' => str_repeat('a', 201)]],
            'closing' => [['status' => 'closed']],
            'unknown purchase type' => [['purchase_type' => 'gift']],
            'four decimals' => [['quantity' => 1.2345]],
            'quantity zero' => [['quantity' => 0]],
            'true as a category' => [['category_id' => true]],
            'another project\'s category' => [['category_id' => 999999]],
            'category emptied' => [['category_id' => null]],
            'reference too long' => [['external_reference' => str_repeat('a', 101)]],
            'a title as a list' => [['title' => ['a', ['b']]]],
            'a reference as a list' => [['external_reference' => ['PR-1']]],
            'reference as a number' => [['external_reference' => 7]],
            'a field for people' => [['notes' => 'Internal', 'owner_id' => 1, 'number' => 'X-1', 'parent_id' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('wrongDates')]
    public function test_a_date_is_refused_with_the_message_of_the_write_that_changes_one_packages_dates(array $values)
    {
        $milestones = [['milestone_id' => $this->milestoneId('Order placed'), ...$values]];
        $single = $this->patchJson($this->url()."/{$this->pump->id}/milestones", ['milestones' => $milestones], $this->headers)->assertUnprocessable()->json('errors');

        $this->assertSame(
            collect($single)->mapWithKeys(fn (array $messages, string $field) => ["packages.0.{$field}" => $messages])->all(),
            $this->change([['id' => $this->pump->id, 'milestones' => $milestones]])->assertUnprocessable()->json('errors'),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function wrongDates(): array
    {
        return [
            'no such day' => [['forecast_date' => '2027-02-30']],
            'done in the future' => [['actual_date' => '2027-03-12']],
            'lead time too long' => [['lead_days' => 3651]],
            'a date as a list' => [['forecast_date' => ['2027-05-01', ['x' => 1]]]],
            'an empty list as a date' => [['actual_date' => []]],
            'a milestone as a list' => [['milestone_id' => [1]]],
            'an empty list as a milestone' => [['milestone_id' => []]],
            'junk beside a wrong date' => [['junk' => [1], 'more' => 2, 'lead_days' => -1]],
            'true as a lead time' => [['lead_days' => true]],
            'a field the app works out' => [['due_date' => '2027-05-01']],
            'true as a milestone' => [['milestone_id' => true]],
            'another project\'s milestone' => [['milestone_id' => 999999]],
        ];
    }

    public function test_unknown_keys_are_refused_at_every_level()
    {
        $row = ['id' => $this->pump->id, 'title' => 'New'];
        $message = "This field can't be set through the API.";

        $this->patchJson($this->url(), ['packages' => [$row], 'title' => 'New'], $this->headers)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['title' => $message]);
        $this->change([['id' => $this->transformer->id], [...$row, 'notes' => 'Internal']])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.1.notes' => $message]);
        $this->change([[...$row, 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'overdue' => false]]]])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.0.milestones.0']);
        $this->patchJson($this->url().'?title=Query', ['packages' => [$row]], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['title']);

        $this->assertNothingSaved();
    }

    public function test_a_package_that_is_not_the_projects_is_refused_the_same_whether_it_exists_or_not()
    {
        $elsewhere = $this->addPackage('Elsewhere', project: Project::factory()->create(), category: null);
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Package::factory()->create());

        foreach ([$elsewhere->id, $foreign->id, 999999, 0, -1, PHP_INT_MAX] as $id) {
            $this->change([['id' => $this->pump->id, 'title' => 'New'], ['id' => $id, 'title' => '']])
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors(['packages.1.id' => 'This package is not part of the project.']);
        }
        $this->assertNothingSaved();
    }

    public function test_every_row_names_its_package_once()
    {
        foreach ([null, 'pump', [1], 1.5, 1e30] as $id) {
            $this->change([['id' => $id, 'title' => 'New']])->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.0.id']);
        }
        $this->change([['title' => 'New']])->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.0.id']);
        $this->change([['id' => true, 'title' => 'New']])->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.0.id' => 'Send a number, not true or false.']);
        $this->change([['id' => $this->pump->id, 'title' => 'New'], ['id' => "+{$this->pump->id}", 'title' => 'Newer']])
            ->assertUnprocessable()->assertJsonValidationErrors(['packages.1.id' => 'Each package can be sent only once.']);

        foreach (['all', null, ['x'], ['a' => ['id' => $this->pump->id]], [[]]] as $packages) {
            $this->patchJson($this->url(), ['packages' => $packages], $this->headers)->assertUnprocessable();
        }
        $this->assertNothingSaved();
    }

    public function test_ids_sent_as_text_are_the_same_ids()
    {
        Queue::fake();

        $this->change([['id' => "+{$this->pump->id}", 'category_id' => "+{$this->electrical->id}", 'milestones' => [['milestone_id' => (string) $this->milestoneId('Order placed'), 'lead_days' => null]]]])
            ->assertOk()->assertJsonPath('data.0.id', $this->pump->id);

        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    public function test_lists_that_are_too_long_are_refused_without_checking_their_rows()
    {
        $this->change(array_fill(0, 3000, ['id' => $this->pump->id, 'title' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors(['packages'])->assertJsonMissingValidationErrors(['packages.101.id', 'packages.0.title']);
        $this->change([['id' => $this->pump->id, 'milestones' => array_fill(0, 3000, ['milestone_id' => 0])]])
            ->assertUnprocessable()->assertJsonValidationErrors(['packages.0.milestones'])->assertJsonMissingValidationErrors(['packages.0.milestones.101.milestone_id']);
    }

    /** Each row of dates costs some milliseconds to check and save, so a request can't ask for 100 packages with 100 each. */
    public function test_the_rows_of_dates_are_limited_over_all_packages_together()
    {
        $packages = [$this->transformer, $this->pump, $this->addPackage('Crane')];
        $rows = fn (int $count) => array_fill(0, $count, ['milestone_id' => 0]);
        $full = array_map(fn (Package $package) => ['id' => $package->id, 'milestones' => $rows(100)], $packages);

        $this->change($full)->assertUnprocessable()->assertJsonMissingValidationErrors(['packages'])->assertJsonValidationErrors(['packages.2.milestones.99.milestone_id']);
        $this->change([...$full, ['id' => $this->addPackage('Valve')->id, 'milestones' => $rows(1)]])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages' => 'Send at most 300 rows of milestone dates in one request, all packages together.']);
    }

    public function test_finished_packages_refuse_the_whole_request_and_are_named()
    {
        config(['app.debug' => false]);
        $sub = $this->addPackage('Core', $this->transformer);
        $below = $this->addPackage('Bolts', $sub);
        $this->transformer->forceFill(['status' => PackageStatus::Cancelled])->save();

        $this->change([['id' => $below->id, 'title' => 'New'], ['id' => $this->pump->id, 'title' => 'New'], ['id' => $this->transformer->id]])
            ->assertConflict()
            ->assertExactJson(['message' => "These packages are finished: they, or a package above them, are closed or cancelled. Leave them out, or open them again in the app: {$this->transformer->id}, {$below->id}."]);

        $this->assertSame(['Pump', 'Bolts'], [$this->pump->fresh()?->title, $below->fresh()?->title]);
    }

    public function test_a_reference_belongs_to_one_package()
    {
        $taken = 'Another package of this project already has this reference.';
        $this->pump->update(['external_reference' => 'PR-2']);

        $this->change([['id' => $this->transformer->id, 'external_reference' => 'PR-2']])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.0.external_reference' => $taken]);
        $this->change([['id' => $this->transformer->id, 'external_reference' => 'PR-3'], ['id' => $this->pump->id, 'external_reference' => 'PR-3']])
            ->assertUnprocessable()->assertJsonValidationErrors(['packages.1.external_reference' => 'Each reference can be sent only once.']);
        // Not even when the package that has it gives it up in the same request.
        $this->change([['id' => $this->pump->id, 'external_reference' => null], ['id' => $this->transformer->id, 'external_reference' => 'PR-2']])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.1.external_reference' => $taken]);
        $this->assertSame('PR-2', $this->pump->fresh()?->external_reference);

        // Its own one again, one another project has, and ones that only look like the same number.
        $this->addPackage('Elsewhere', project: Project::factory()->create(), category: null)->forceFill(['external_reference' => '1e1'])->save();
        $this->change([['id' => $this->pump->id, 'external_reference' => 'PR-2'], ['id' => $this->transformer->id, 'external_reference' => '1e1']])->assertOk();
        $this->change([['id' => $this->pump->id, 'external_reference' => '10'], ['id' => $this->transformer->id, 'external_reference' => '1e1']])->assertOk();
        $this->change([['id' => $this->pump->id, 'external_reference' => null], ['id' => $this->transformer->id, 'external_reference' => '']])
            ->assertOk()->assertJsonPath('data.*.external_reference', [null, null]);
    }

    public function test_a_reference_taken_while_saving_is_refused_and_names_the_row()
    {
        $crane = $this->addPackage('Crane');
        Package::updating(function (Package $package) use ($crane): void {
            if ($package->is($this->pump)) {
                Package::query()->whereKey($crane->id)->update(['external_reference' => 'PR-1']);
            }
        });

        $this->change([['id' => $this->transformer->id, 'title' => 'New'], ['id' => $this->pump->id, 'external_reference' => 'PR-1']])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['packages.1.external_reference' => 'Another package of this project already has this reference.']);
        $this->assertNothingSaved();
    }

    /** The rule looks at each package: a sub-package, or one that never had a category, may be without. */
    public function test_a_category_is_needed_only_where_the_number_shows_it()
    {
        $this->project->forceFill(['number_includes_category' => true])->save();
        $sub = $this->addPackage('Core', $this->transformer);
        $without = $this->addPackage('Cables', category: null);

        $this->change([['id' => $sub->id, 'category_id' => null], ['id' => $without->id, 'category_id' => null], ['id' => $this->pump->id, 'category_id' => null]])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['packages.2.category_id']);
        $this->change([['id' => $sub->id, 'category_id' => null], ['id' => $without->id, 'category_id' => null]])
            ->assertOk()->assertJsonPath('data.*.category', [null, null]);
    }

    public function test_every_planned_date_that_would_move_is_named_and_nothing_is_saved()
    {
        $order = $this->milestoneId('Order placed');
        $first = (int) $this->project->milestones()->firstOrFail()->id;
        $this->fillIn($this->transformer, 'Order placed', ['planned_date' => '2027-04-01']);
        $this->fillIn($this->pump, 'Order placed', ['planned_date' => '2027-04-01']);

        $this->change([
            ['id' => $this->transformer->id, 'title' => 'New', 'milestones' => [['milestone_id' => $order, 'planned_date' => '2027-05-01']]],
            ['id' => $this->pump->id, 'milestones' => [['milestone_id' => $order, 'planned_date' => null], ['milestone_id' => $first, 'lead_days' => 3]]],
        ])->assertUnprocessable()->assertOnlyJsonValidationErrors([
            'packages.0.milestones.0.planned_date' => 'A planned date that is set can be changed only in the app, by a project manager.',
            'packages.1.milestones.0.planned_date' => 'A planned date that is set can be changed only in the app, by a project manager.',
            'packages.1.milestones.1.lead_days' => 'The first milestone has no lead time: it counts from the milestone before.',
        ]);
        $this->assertSame('Main transformer', $this->transformer->fresh()?->title);

        $this->change([['id' => $this->pump->id, 'milestones' => [['milestone_id' => $order, 'planned_date' => '2027-04-01', 'forecast_date' => '2027-05-01']]]])->assertOk();
    }

    /** The fields are checked before the packages are locked, so someone may remove one of these in between. */
    public function test_a_category_or_milestone_removed_after_the_check_is_refused_and_names_the_row()
    {
        $category = ProjectCategory::factory()->for($this->project)->create();
        $milestoneId = $this->milestoneId('Order placed');
        $category->delete();
        $this->project->milestones()->whereKey($milestoneId)->delete();
        $unchanged = ['id' => $this->transformer->id, 'fields' => ['category_id' => $this->electrical->id], 'milestones' => []];

        foreach ([
            'packages.1.category_id' => ['fields' => ['category_id' => $category->id], 'milestones' => []],
            'packages.1.milestones.0.milestone_id' => ['fields' => [], 'milestones' => [['milestone_id' => $milestoneId, 'lead_days' => 3]]],
        ] as $field => $change) {
            try {
                app(ChangeOpenPackages::class)->handle($this->project, [$unchanged, ['id' => $this->pump->id, ...$change]]);
                $this->fail("{$field} was not refused.");
            } catch (ValidationException $exception) {
                $this->assertSame([$field], array_keys($exception->errors()));
            }
        }
    }

    public function test_first_categories_chosen_after_the_check_are_not_emptied_and_the_rows_are_named()
    {
        $this->project->forceFill(['number_includes_category' => true])->save();
        $cables = $this->addPackage('Cables', category: null);
        Package::query()->whereKey($cables->id)->update(['category_id' => $this->electrical->id]);
        $stillWithout = $this->addPackage('Trays', category: null);
        $sub = $this->addPackage('Drum', $cables);
        $emptied = fn (Package $package) => ['id' => $package->id, 'fields' => ['category_id' => null, 'title' => 'New'], 'milestones' => []];

        try {
            app(ChangeOpenPackages::class)->handle($this->project, array_map($emptied, [$stillWithout, $cables, $sub, $this->pump]));
            $this->fail('The categories were emptied.');
        } catch (ValidationException $exception) {
            $message = ['Choose a category. It is part of the package number.'];
            $this->assertSame(['packages.1.category_id' => $message, 'packages.3.category_id' => $message], $exception->errors());
        }
        $this->assertSame('Trays', $stillWithout->fresh()?->title);

        app(ChangeOpenPackages::class)->handle($this->project, array_map($emptied, [$stillWithout, $sub]));
        $this->assertSame(['New', null], [$sub->fresh()?->title, $sub->fresh()?->category_id]);
    }

    public function test_only_packages_that_really_change_are_recorded_and_checked_for_risk()
    {
        Queue::fake();
        $crane = $this->addPackage('Crane');
        $before = $this->pump->fresh()?->updated_at;
        $last = (int) AuditEntry::query()->max('id');
        $this->travel(1)->hours();
        $same = ['id' => $this->pump->id, 'title' => 'Pump', 'category_id' => $this->electrical->id, 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'forecast_date' => null]]];

        $this->change([$same, ['id' => $crane->id]])->assertOk();
        Queue::assertNotPushed(CheckProjectRisks::class);
        $this->assertSame(0, AuditEntry::query()->where('id', '>', $last)->count());

        $this->change([
            ['id' => $crane->id, 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'forecast_date' => '2027-05-01']]],
            $same,
            ['id' => $this->transformer->id, 'status' => 'ordered', 'description' => 'Secret text'],
        ])->assertOk();

        Queue::assertPushed(CheckProjectRisks::class, 1);
        Queue::assertPushed(CheckProjectRisks::class, fn (CheckProjectRisks $job) => $job->projectId === $this->project->id
            && $job->changedById === null && $job->savedPackageIds === [$crane->id, $this->transformer->id]);
        $this->assertEquals($before, $this->pump->fresh()?->updated_at);
        $this->assertTrue($crane->fresh()?->updated_at?->isAfter($before));

        $entries = AuditEntry::query()->where('id', '>', $last)->orderBy('id')->get();
        $this->assertSame([['ppr.package_milestone', $crane->id], ['ppr.package', $this->transformer->id]], $entries->map(fn (AuditEntry $entry) => [$entry->subject_type, $entry->package_id])->all());
        foreach ($entries as $entry) {
            $this->assertSame([AuditActor::API_CLIENT, null, $this->client->id], [$entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id]);
            $this->assertStringNotContainsString('Secret text', (string) json_encode($entry->changes));
        }
    }

    /** Two requests with the same packages in another order would otherwise each wait for the other. */
    public function test_all_packages_are_locked_at_once_in_id_order_before_anything_is_changed()
    {
        $this->assertLessThan($this->pump->id, $this->transformer->id);

        $queries = $this->queriesOf([
            ['id' => $this->pump->id, 'category_id' => $this->electrical->id, 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'lead_days' => 3]]],
            ['id' => $this->transformer->id, 'title' => 'New'],
        ]);
        $locks = array_values(array_filter($queries, fn (string $sql) => preg_match('/ for (update|share|key share)$/', $sql) === 1));
        $firstChange = array_find_key($queries, fn (string $sql) => str_starts_with($sql, 'update "package') || str_starts_with($sql, 'insert into "package'));

        $this->assertCount(4, $locks);
        $this->assertMatchesRegularExpression('/from "projects" .* for key share$/', $locks[0]);
        $this->assertMatchesRegularExpression('/from "packages" .* in \(.*\) .*order by "(packages"\.")?id" asc for update$/', $locks[1]);
        $this->assertMatchesRegularExpression('/from "project_categories" .* order by "id" asc for share$/', $locks[2]);
        $this->assertMatchesRegularExpression('/from "project_milestones" .* for share$/', $locks[3]);
        $this->assertNotNull($firstChange);
        $this->assertGreaterThan(array_search($locks[3], $queries, true), $firstChange);
    }

    /**
     * PostgreSQL checks a row's foreign keys again when the same transaction changes it a second time. That locks the
     * project and the parent while many packages are locked, and adding a sub-package holds those the other way round.
     */
    public function test_a_package_is_written_once_however_long_saving_its_dates_takes()
    {
        $row = fn (Package $package) => ['id' => $package->id, 'title' => 'New', 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'forecast_date' => '2027-05-01']]];
        // Registered after the ids were read, as the clock moves on with every record saved.
        $rows = [$row($this->transformer), $row($this->pump)];
        Package::updated(fn () => $this->travel(1)->seconds());
        PackageMilestone::saved(fn () => $this->travel(1)->seconds());

        $updates = array_filter($this->queriesOf($rows), fn (string $sql) => str_starts_with($sql, 'update "packages"'));

        $this->assertCount(2, $updates);
        $this->assertTrue($this->pump->fresh()?->updated_at?->isAfter($this->pump->updated_at));
    }

    /** Two requests that take the same references in another order would each wait for the other. */
    public function test_references_are_taken_in_their_own_order_and_refusals_stay_in_the_order_sent()
    {
        $rows = [
            ['id' => $this->pump->id, 'external_reference' => 'PR-2'],
            ['id' => $this->transformer->id, 'external_reference' => 'PR-1'],
        ];
        $last = (int) AuditEntry::query()->max('id');
        $this->change($rows)->assertOk()->assertJsonPath('data.0.id', $this->pump->id);
        $this->assertSame(
            [$this->transformer->id, $this->pump->id],
            AuditEntry::query()->where('id', '>', $last)->where('subject_type', 'ppr.package')->orderBy('id')->pluck('subject_id')->all(),
        );

        $first = ['milestones' => [['milestone_id' => $this->milestoneId('Specification ready'), 'lead_days' => 3]]];
        $errors = $this->change([
            [...$rows[0], ...$first, 'external_reference' => 'PR-4'],
            [...$rows[1], ...$first, 'external_reference' => 'PR-3'],
        ])->assertUnprocessable()->json('errors');
        $this->assertSame(['packages.0.milestones.0.lead_days', 'packages.1.milestones.0.lead_days'], array_keys($errors));
    }

    /** Another save can still take a lock in the other order; the database then ends one of the two. */
    public function test_a_save_that_ends_in_a_deadlock_starts_over_and_keeps_nothing_of_the_first_try()
    {
        $last = (int) AuditEntry::query()->max('id');
        $rows = [
            ['id' => $this->transformer->id, 'fields' => ['title' => 'New'], 'milestones' => [['milestone_id' => $this->milestoneId('Order placed'), 'forecast_date' => '2027-05-01']]],
            ['id' => $this->pump->id, 'fields' => ['title' => 'Pump'], 'milestones' => []],
        ];
        $connection = DB::connection();
        $database = Mockery::mock(DB::getFacadeRoot());
        // The test's own transaction is open, and Laravel starts over only when none is.
        $database->shouldReceive('transaction')->once()->with(Mockery::type(Closure::class), 3)->andReturnUsing(function (Closure $save) use ($connection) {
            $connection->beginTransaction();
            $save();
            $connection->rollBack();

            return $connection->transaction($save);
        });
        DB::swap($database);

        $this->assertSame([$this->transformer->id], app(ChangeOpenPackages::class)->handle($this->project, $rows));
        $this->assertSame('New', $this->transformer->fresh()?->title);
        $this->assertSame(1, PackageMilestone::query()->count());
        $this->assertSame(2, AuditEntry::query()->where('id', '>', $last)->count());
    }

    /** Laravel's validator spells out everything in a list it checks, so a megabyte of junk would cost seconds. */
    public function test_junk_in_a_row_never_reaches_the_validators()
    {
        $junk = array_fill_keys(array_map(fn (int $number) => "junk{$number}", range(1, 500)), 1);
        $order = $this->milestoneId('Order placed');
        $sizes = [];
        $factory = app('validator');
        $factory->resolver(function (Translator $translator, array $data, mixed ...$rest) use (&$sizes): Validator {
            $sizes[] = count($data, COUNT_RECURSIVE);

            return new Validator($translator, $data, ...$rest);
        });

        foreach ([
            'packages.0.junk1' => $junk,
            'packages.0.id' => ['id' => $junk],
            'packages.0.milestones.0' => ['milestones' => [['milestone_id' => $order, ...$junk]]],
            'packages.0.milestones.0.milestone_id' => ['milestones' => [['milestone_id' => $junk]]],
            'packages.0.milestones.0.forecast_date' => ['milestones' => [['milestone_id' => $order, 'forecast_date' => $junk]]],
        ] as $field => $row) {
            $this->change([['id' => $this->pump->id, ...$row]])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->assertNotEmpty($sizes);
        $this->assertLessThan(20, max($sizes));
    }

    /**
     * The risk check, its reminders and taking someone off their packages lock many at once too, and can run while a
     * request is saving.
     */
    public function test_the_apps_own_changes_to_many_packages_lock_them_in_the_same_order()
    {
        $member = ProjectMember::factory()->for($this->project)->create(['role' => ProjectRole::Buyer]);
        foreach ([$this->pump, $this->transformer] as $package) {
            $package->forceFill(['owner_id' => $member->user_id, 'buyer_id' => $member->user_id])->save();
            $this->fillIn($package, 'Order placed', ['planned_date' => '2027-03-01']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        CheckProjectRisks::dispatchSync($this->project->id);
        app(UnassignMemberFromPackages::class)->handle($member, null);
        DB::disableQueryLog();

        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertMatchesRegularExpression('/order by packages\.id\s+for no key update of packages\s+\)\s+update packages\s+set notified_risk_level/', $queries);
        $this->assertMatchesRegularExpression('/insert into sent_reminders [^"]+\sorder by reminders\.package_id\s+on conflict/', $queries);
        $this->assertMatchesRegularExpression('/from "packages" [^\n]+ order by "id" asc for update\nupdate packages set owner_id = null/', $queries);
        $this->assertSame(0, Package::query()->where('owner_id', $member->user_id)->orWhere('buyer_id', $member->user_id)->count());
    }

    public function test_only_the_writes_grow_with_the_number_of_packages()
    {
        // The risk check runs in the background, with queries of its own.
        Queue::fake();
        $packages = [$this->transformer, $this->pump];
        foreach (range(1, 18) as $number) {
            $packages[] = $this->addPackage("Part {$number}", $number % 3 === 0 ? $this->transformer : $this->pump);
        }
        $order = $this->milestoneId('Order placed');
        $site = $this->milestoneId('Required on site');
        foreach ($packages as $package) {
            $this->fillIn($package, 'Order placed', ['planned_date' => '2027-04-01']);
        }
        $rows = fn (array $packages, string $suffix, ?string $date) => array_map(fn (Package $package) => [
            'id' => $package->id, 'title' => $package->title.$suffix, 'category_id' => $this->electrical->id, 'external_reference' => $suffix === '' ? null : "PR-{$package->id}",
            'milestones' => [['milestone_id' => $order, 'planned_date' => '2027-04-01', 'forecast_date' => $date], ['milestone_id' => $site, 'forecast_date' => $date]],
        ], $packages);
        // Sub-packages, as only those need a look at the packages above them.
        $two = array_slice($packages, 2, 2);
        // The first call also records when the client was last used; counting starts after it.
        $this->change([])->assertOk();

        $this->assertCount(count($this->queriesOf($rows($two, '', null))), $this->queriesOf($rows($packages, '', null)));

        $forTwo = $this->queriesOf($rows($two, ' new', '2027-05-01'));
        $forAll = $this->queriesOf($rows($packages, ' newer', '2027-05-02'));
        $reads = fn (array $queries) => array_values(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'select')));
        $this->assertCount(count($reads($forTwo)), $reads($forAll));
        // Per package: itself, the two milestones, and an entry in the audit log for each.
        $this->assertSame(18 * 6, count($forAll) - count($forTwo));
    }

    /**
     * @param  array<mixed>  $packages
     * @return TestResponse<Response>
     */
    private function change(array $packages): TestResponse
    {
        return $this->patchJson($this->url(), ['packages' => $packages], $this->headers);
    }

    /**
     * @param  array<mixed>  $packages
     * @return list<string>
     */
    private function queriesOf(array $packages): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->change($packages)->assertOk();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    /**
     * @return TestResponse<Response>
     */
    private function sendRaw(string $url, string $body): TestResponse
    {
        return $this->call('PATCH', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->headers['Authorization'],
        ], $body);
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(['Main transformer', 'Pump'], [$this->transformer->fresh()?->title, $this->pump->fresh()?->title]);
        $this->assertSame(0, PackageMilestone::query()->count());
    }

    private function addPackage(string $title, ?Package $parent = null, ?Project $project = null, ProjectCategory|false|null $category = false): Package
    {
        return app(CreatePackage::class)->handle(($project ?? $this->project)->fresh(), $title, $category === false ? $this->electrical : $category, $parent);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function fillIn(Package $package, string $milestone, array $values): void
    {
        PackageMilestone::factory()->for($package)->for($this->project->milestones()->where('name', $milestone)->firstOrFail())->create($values);
    }

    private function milestoneId(string $name): int
    {
        return (int) $this->project->milestones()->where('name', $name)->firstOrFail()->id;
    }

    private function url(): string
    {
        return "/api/v1/projects/{$this->project->id}/packages";
    }
}
