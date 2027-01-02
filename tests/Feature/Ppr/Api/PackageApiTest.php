<?php

namespace Tests\Feature\Ppr\Api;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\PurchaseType;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Risk\ProjectRisks;
use App\Modules\Ppr\Scheduling\ProjectSchedules;
use App\Modules\Ppr\Scheduling\ScheduledMilestone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Packages through the API carry work data only, with dates and risk worked out by the same rules as the
 * app's own pages (ProjectSchedules, ProjectRisks).
 */
class PackageApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Project $project;

    private ProjectCategory $electrical;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-10 12:00:00');
        $this->setUpPassportKeys();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100']);
        $this->electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE', 'name' => 'Electrical']);
        $client = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
    }

    public function test_a_package_is_returned_with_only_the_work_data()
    {
        $owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'olivia@example.com']);
        $buyer = User::factory()->create(['name' => 'Bert Buyer', 'email' => 'bert@example.com']);
        $transformer = $this->addPackage('Main transformer');
        $transformer->forceFill([
            'description' => 'Oil-filled',
            'status' => PackageStatus::Ordered,
            'purchase_type' => PurchaseType::Equipment,
            'quantity' => '2.5',
            'unit' => 'pcs',
            'external_reference' => 'PR-4711',
            'notes' => 'Internal: supplier is slow',
            'owner_id' => $owner->id,
            'buyer_id' => $buyer->id,
            'risk_flag_reason' => 'Rumour of strike at the factory',
            'risk_flagged_by_id' => $owner->id,
            'risk_flagged_at' => now(),
        ])->save();
        $this->fillIn($transformer, 'Order placed', ['planned_date' => '2027-03-01', 'lead_days' => 30]);
        $this->fillIn($transformer, 'Required on site', ['planned_date' => '2027-06-01', 'forecast_date' => '2027-06-11']);

        $response = $this->getJson(route('api.v1.projects.packages.show', [$this->project->id, $transformer->id]), $this->headers)
            ->assertOk()
            ->assertJsonPath('as_of', '2027-03-10')
            ->assertJsonPath('data.id', $transformer->id)
            ->assertJsonPath('data.number', $transformer->number)
            ->assertJsonPath('data.external_reference', 'PR-4711')
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.title', 'Main transformer')
            ->assertJsonPath('data.description', 'Oil-filled')
            ->assertJsonPath('data.category', ['id' => $this->electrical->id, 'code' => 'ELE', 'name' => 'Electrical'])
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.purchase_type', 'equipment')
            ->assertJsonPath('data.quantity', 2.5)
            ->assertJsonPath('data.unit', 'pcs')
            ->assertJsonPath('data.flagged', true)
            ->assertJsonPath('data.finished', false)
            ->assertJsonPath('data.risk', ['level' => 'red', 'reasons' => ['manual_flag', 'overdue', 'late']])
            ->assertJsonPath('data.need_date', '2027-06-01')
            ->assertJsonPath('data.expected_need_date', '2027-06-11')
            ->assertJsonPath('data.float_days', -10)
            ->assertJsonPath('data.expected_need_date_with_sub_packages', '2027-06-11')
            ->assertJsonPath('data.float_days_with_sub_packages', -10)
            ->assertJsonPath('data.created_at', $transformer->created_at?->toIso8601String());

        $this->assertSame(['data', 'as_of'], array_keys($response->json()));
        $this->assertSame([
            'id', 'number', 'external_reference', 'parent_id', 'title', 'description', 'category', 'status', 'purchase_type', 'quantity', 'unit',
            'flagged', 'finished', 'risk', 'need_date', 'expected_need_date', 'float_days',
            'expected_need_date_with_sub_packages', 'float_days_with_sub_packages', 'milestones', 'created_at', 'updated_at',
        ], array_keys($response->json('data')));

        $orderPlaced = $this->project->milestones()->where('name', 'Order placed')->firstOrFail();
        $this->assertSame($this->project->milestones()->pluck('id')->all(), $response->json('data.milestones.*.milestone_id'));
        $this->assertSame([
            'milestone_id' => $orderPlaced->id, 'planned_date' => '2027-03-01', 'forecast_date' => null, 'actual_date' => null,
            'lead_days' => 30, 'expected_date' => '2027-03-10', 'due_date' => '2027-03-01', 'latest_date' => null, 'overdue' => true,
        ], $response->json('data.milestones.3'));

        foreach (['Olivia', 'olivia@example.com', 'Bert', 'bert@example.com', 'Internal', 'strike', 'owner_id', 'buyer_id', 'notes', 'risk_flag', 'number_path', 'company_id', 'notified_risk_level'] as $leftOut) {
            $this->assertStringNotContainsString($leftOut, $response->getContent());
        }
    }

    public function test_a_package_with_nothing_filled_in_still_lists_every_milestone()
    {
        $empty = $this->addPackage('Cables', inCategory: false);

        $response = $this->getJson(route('api.v1.projects.packages.show', [$this->project->id, $empty->id]), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.quantity', null)
            ->assertJsonPath('data.need_date', null)
            ->assertJsonPath('data.float_days', null)
            ->assertJsonPath('data.risk', ['level' => 'amber', 'reasons' => ['no_need_date', 'no_owner', 'no_buyer']]);

        $this->assertCount(7, $response->json('data.milestones'));
        $this->assertSame([
            'milestone_id', 'planned_date', 'forecast_date', 'actual_date', 'lead_days', 'expected_date', 'due_date', 'latest_date', 'overdue',
        ], array_keys($response->json('data.milestones.0')));
    }

    public function test_dates_and_risk_are_what_the_apps_own_rules_give()
    {
        $transformer = $this->addPackage('Transformer');
        $core = $this->addPackage('Core', $transformer);
        $bolts = $this->addPackage('Bolts', $core);
        $pump = $this->addPackage('Pump');
        $this->fillIn($transformer, 'Specification ready', ['actual_date' => '2027-01-05']);
        $this->fillIn($transformer, 'Order placed', ['planned_date' => '2027-04-01', 'lead_days' => 20]);
        $this->fillIn($transformer, 'Required on site', ['planned_date' => '2027-06-01', 'forecast_date' => '2027-05-01', 'lead_days' => 14]);
        $this->fillIn($core, 'Required on site', ['forecast_date' => '2027-05-15']);
        $this->fillIn($bolts, 'Required on site', ['planned_date' => '2027-07-01', 'forecast_date' => '2027-06-11']);
        $this->fillIn($pump, 'Order placed', ['planned_date' => '2027-03-01']);
        $this->fillIn($pump, 'Required on site', ['planned_date' => '2027-03-20']);

        $rows = ProjectRisks::packageRows($this->project)->get();
        $schedules = ProjectSchedules::for($this->project, $rows, '2027-03-10');
        $risks = ProjectRisks::fromRows($this->project, $rows, $schedules);

        $response = $this->getJson(route('api.v1.projects.packages.index', $this->project->id), $this->headers)->assertOk();

        $this->assertSame([$transformer->id, $core->id, $bolts->id, $pump->id], $response->json('data.*.id'));
        foreach ($response->json('data') as $package) {
            $schedule = $schedules->of($package['id']);
            $this->assertSame($risks[$package['id']]->level->value, $package['risk']['level']);
            $this->assertSame(array_map(fn ($reason) => $reason->value, $risks[$package['id']]->reasons), $package['risk']['reasons']);
            $this->assertSame($schedule->needDate(), $package['need_date']);
            $this->assertSame($schedule->expectedNeedDate(), $package['expected_need_date']);
            $this->assertSame($schedule->float(), $package['float_days']);
            $this->assertSame($schedules->expectedNeedDateWithSubPackages($package['id']), $package['expected_need_date_with_sub_packages']);
            $this->assertSame($schedules->floatWithSubPackages($package['id']), $package['float_days_with_sub_packages']);
            $this->assertSame(array_map(fn (ScheduledMilestone $milestone) => [
                'milestone_id' => $milestone->milestoneId,
                'expected_date' => $milestone->expected,
                'due_date' => $milestone->due(),
                'latest_date' => $milestone->latest,
                'overdue' => $milestone->isOverdue('2027-03-10'),
            ], $schedule->milestones()), array_map(fn (array $milestone) => array_intersect_key($milestone, array_flip([
                'milestone_id', 'expected_date', 'due_date', 'latest_date', 'overdue',
            ])), $package['milestones']));
        }
        // The sub-packages hold the transformer up: its own date is fine, the one below it isn't.
        $this->assertSame('2027-06-11', $response->json('data.0.expected_need_date_with_sub_packages'));
        $this->assertSame(-10, $response->json('data.0.float_days_with_sub_packages'));
        $this->assertSame('red', $response->json('data.3.risk.level'));
    }

    public function test_finished_packages_and_those_below_them_are_never_overdue_or_at_risk()
    {
        $closed = $this->addPackage('Closed one');
        $below = $this->addPackage('Below it', $closed);
        $closed->forceFill(['status' => PackageStatus::Closed])->save();
        $cancelled = $this->addPackage('Cancelled one');
        $cancelled->forceFill(['status' => PackageStatus::Cancelled])->save();

        foreach ([$closed, $below, $cancelled] as $package) {
            $this->fillIn($package, 'Order placed', ['planned_date' => '2027-01-01']);
        }

        $response = $this->getJson(route('api.v1.projects.packages.index', $this->project->id), $this->headers)->assertOk();

        foreach ($response->json('data') as $package) {
            $this->assertTrue($package['finished']);
            $this->assertSame(['level' => 'none', 'reasons' => []], $package['risk']);
            $this->assertNotContains(true, array_column($package['milestones'], 'overdue'));
        }
        $this->assertSame('draft', $response->json('data.1.status'));
    }

    public function test_pages_walk_every_package_exactly_once_and_include_cancelled_and_closed_ones()
    {
        $first = $this->addPackage('First');
        $this->addPackage('Part', $first);
        $this->addPackage('Second')->forceFill(['status' => PackageStatus::Cancelled])->save();
        $this->addPackage('Third')->forceFill(['status' => PackageStatus::Closed])->save();
        $this->addPackage('Fourth');
        $seen = [];
        $cursor = null;

        do {
            $page = $this->getJson(route('api.v1.projects.packages.index', ['project' => $this->project->id, 'per_page' => 2, 'cursor' => $cursor]), $this->headers)
                ->assertOk()
                ->assertJsonPath('as_of', '2027-03-10');
            $seen = [...$seen, ...$page->json('data.*.id')];
            $cursor = $page->json('next_cursor');
        } while ($cursor !== null);

        $this->assertSame(Package::query()->where('project_id', $this->project->id)->orderBy('id')->pluck('id')->all(), $seen);
        $this->assertCount(5, $seen);
    }

    public function test_the_list_filters_by_status()
    {
        $ordered = $this->addPackage('Ordered');
        $ordered->forceFill(['status' => PackageStatus::Ordered])->save();
        $this->addPackage('Draft');

        $this->getJson(route('api.v1.projects.packages.index', ['project' => $this->project->id, 'status' => 'ordered']), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$ordered->id]);
    }

    public function test_the_list_finds_a_package_by_its_exact_reference_in_the_other_system()
    {
        $wanted = $this->addPackage('Wanted');
        $wanted->forceFill(['external_reference' => 'PR-1'])->save();
        $this->addPackage('Longer')->forceFill(['external_reference' => 'PR-10'])->save();
        $zero = $this->addPackage('Zero');
        $zero->forceFill(['external_reference' => '0'])->save();
        $this->addPackage('Without');
        $elsewhere = Project::factory()->create();
        Package::factory()->for($elsewhere)->create(['external_reference' => 'PR-1']);

        foreach ([['PR-1', [$wanted->id]], [' PR-1 ', [$wanted->id]], ['0', [$zero->id]], ['pr-1', []], ['PR-%', []], ['PR-2', []]] as [$reference, $found]) {
            $this->assertSame($found, $this->getJson(route('api.v1.projects.packages.index', ['project' => $this->project->id, 'external_reference' => $reference]), $this->headers)
                ->assertOk()
                ->json('data.*.id'));
        }
    }

    /** What a system typed stays out of the log, whatever the answer. */
    public function test_the_reference_looked_for_is_never_logged()
    {
        $noAccess = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient())];
        $log = new TestHandler;
        Log::extend('kept-for-the-test', fn () => new Logger('api', [$log]));
        config(['logging.channels.api' => ['driver' => 'kept-for-the-test']]);
        Log::forgetChannel('api');
        $list = fn (int $project, array $more = []) => route('api.v1.projects.packages.index', ['project' => $project, 'status' => 'ordered', 'external_reference' => 'Typed text', ...$more]);

        $this->getJson($list($this->project->id), $this->headers)->assertOk();
        $this->getJson($list($this->project->id, ['per_page' => 0]), $this->headers)->assertUnprocessable();
        $this->getJson($list(999999), $this->headers)->assertNotFound();
        $this->getJson($list($this->project->id), $noAccess)->assertForbidden();

        $contexts = array_map(fn (LogRecord $record) => $record->context, $log->getRecords());
        $this->assertSame([200, 422, 404, 403], array_column($contexts, 'status'));
        foreach ($contexts as $context) {
            // A fixed choice is kept once the call was accepted; of a refused call nothing typed is.
            $this->assertSame([$context['status'] === 200 ? 'ordered' : '(not logged)', '(not logged)'], [$context['query']['status'], $context['query']['external_reference']]);
            $this->assertStringNotContainsString('Typed text', (string) json_encode($context));
        }
    }

    public function test_invalid_filters_and_paging_are_rejected()
    {
        foreach ([['status' => 'nope'], ['status' => ['ordered']], ['external_reference' => ['PR-1']], ['external_reference' => str_repeat('a', 101)], ['external_reference' => ''], ['external_reference' => ' '], ['per_page' => 0], ['per_page' => 201], ['cursor' => 'garbage']] as $query) {
            $this->getJson(route('api.v1.projects.packages.index', ['project' => $this->project->id, ...$query]), $this->headers)
                ->assertUnprocessable();
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_packages_or_page_size()
    {
        $first = $this->addPackage('First');
        $list = route('api.v1.projects.packages.index', ['project' => $this->project->id, 'per_page' => 1]);
        $show = route('api.v1.projects.packages.show', [$this->project->id, $first->id]);
        // The first call also records when the client was last used; counting starts after it.
        $this->getJson($list, $this->headers)->assertOk();
        $listQueries = $this->countQueries($list);
        $showQueries = $this->countQueries($show);

        foreach (range(1, 10) as $count) {
            $package = $this->addPackage("Package {$count}");
            $subPackage = $this->addPackage("Part {$count}", $package, inCategory: false);

            foreach ([$package, $subPackage] as $withDates) {
                $this->fillIn($withDates, 'Specification ready', ['actual_date' => '2027-01-05']);
                $this->fillIn($withDates, 'Order placed', ['planned_date' => '2027-03-01', 'lead_days' => 20]);
                $this->fillIn($withDates, 'Required on site', ['planned_date' => '2027-06-01', 'forecast_date' => '2027-05-20']);
            }
        }

        $this->assertSame($listQueries, $this->countQueries($list));
        $this->assertSame($listQueries, $this->countQueries(route('api.v1.projects.packages.index', ['project' => $this->project->id, 'per_page' => 200])));
        $this->assertSame($showQueries, $this->countQueries($show));
    }

    /**
     * Every package request works out the whole project, so these endpoints have a lower limit of their own.
     */
    public function test_package_requests_have_their_own_lower_limit_per_client()
    {
        $package = $this->addPackage('Main transformer');
        $otherClient = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($otherClient, [$this->project->id]);
        $otherHeaders = ['Authorization' => 'Bearer '.$this->accessTokenFor($otherClient)];
        $list = route('api.v1.projects.packages.index', $this->project->id);
        $show = route('api.v1.projects.packages.show', [$this->project->id, $package->id]);

        for ($request = 1; $request <= 30; $request++) {
            $this->getJson($request % 2 === 0 ? $list : $show, $this->headers)->assertOk();
        }

        $this->getJson($list, $this->headers)->assertTooManyRequests();
        $this->getJson($show, $this->headers)->assertTooManyRequests();
        $this->getJson(route('api.v1.projects.show', $this->project->id), $this->headers)->assertOk();
        $this->getJson($list, $otherHeaders)->assertOk();
    }

    private function addPackage(string $title, ?Package $parent = null, bool $inCategory = true): Package
    {
        return app(CreatePackage::class)->handle($this->project->fresh(), $title, $inCategory ? $this->electrical : null, $parent);
    }

    /**
     * @param  array<string, string|int>  $values
     */
    private function fillIn(Package $package, string $milestoneName, array $values): void
    {
        $milestone = $this->project->milestones()->where('name', $milestoneName)->firstOrFail();

        PackageMilestone::factory()->for($package)->for($milestone)->create($values);
    }

    private function countQueries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url, $this->headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
