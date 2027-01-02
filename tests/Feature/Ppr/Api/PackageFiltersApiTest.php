<?php

namespace Tests\Feature\Ppr\Api;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Actions\Packages\UpdatePackageMilestones;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Dashboard\ProjectAttention;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The filters a system syncing a project's packages uses: what changed, one category, what is overdue or at risk.
 * Status and the reference in the other system are in PackageApiTest.
 */
class PackageFiltersApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Project $project;

    private ProjectCategory $electrical;

    private User $person;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-10 12:00:00');
        $this->setUpPassportKeys();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100', 'number_includes_category' => false]);
        $this->electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE']);
        $this->person = User::factory()->create();
        $client = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client)];
    }

    public function test_updated_since_finds_packages_whose_own_fields_or_dates_changed()
    {
        $renamed = $this->addPackage('Renamed');
        $this->addPackage('Untouched');
        $dated = $this->addPackage('Dated');
        $this->travelTo('2027-03-11 08:00:00');
        $renamed->update(['title' => 'New name']);
        app(UpdatePackageMilestones::class)->handle($dated, [[
            'id' => $this->project->milestones()->firstOrFail()->id, 'planned_date' => null, 'forecast_date' => '2027-05-01', 'actual_date' => null, 'lead_days' => null,
        ]], mayChangePlannedDates: false);

        $this->assertSame([$renamed->id, $dated->id], $this->idsFor(['updated_since' => '2027-03-11T08:00:00+00:00']));
        // The offset counts: this is 07:30 and 08:30 in UTC.
        $this->assertSame([$renamed->id, $dated->id], $this->idsFor(['updated_since' => '2027-03-11T09:30:00+02:00']));
        $this->assertSame([], $this->idsFor(['updated_since' => '2027-03-11T10:30:00+02:00']));
    }

    public function test_the_list_filters_by_category_and_anothers_projects_category_finds_nothing()
    {
        $cable = $this->addPackage('Cable', $this->electrical);
        $this->addPackage('Loose part');
        $elsewhere = ProjectCategory::factory()->for(Project::factory())->create();

        $this->assertSame([$cable->id], $this->idsFor(['category_id' => $this->electrical->id]));
        $this->assertSame([], $this->idsFor(['category_id' => $elsewhere->id]));
        $this->assertSame([], $this->idsFor(['category_id' => 999999]));
    }

    public function test_overdue_and_at_risk_find_exactly_the_packages_the_dashboard_counts()
    {
        $packages = $this->packagesOfEveryRisk();
        $tiles = ProjectAttention::for($this->project)->tiles();

        foreach (['true', '1'] as $yes) {
            $this->assertSame([$packages['overdue']->id, $packages['overdue and flagged']->id], $this->idsFor(['overdue' => $yes]));
            $this->assertSame(
                [$packages['overdue']->id, $packages['overdue and flagged']->id, $packages['late']->id, $packages['no dates']->id],
                $this->idsFor(['at_risk' => $yes]),
            );
        }
        $this->assertSame([2, 4], [$tiles['overdue'], $tiles['red'] + $tiles['amber']]);

        // "No" is the rest: every package is in exactly one of the two lists.
        foreach (['overdue', 'at_risk'] as $filter) {
            foreach (['false', '0'] as $no) {
                $this->assertEqualsCanonicalizing(
                    array_map(fn (Package $package) => $package->id, array_values($packages)),
                    [...$this->idsFor([$filter => 'true']), ...$this->idsFor([$filter => $no])],
                );
            }
        }
    }

    public function test_the_filters_combine_with_each_other_and_with_the_pages()
    {
        $packages = $this->packagesOfEveryRisk();
        $packages['late']->update(['category_id' => $this->electrical->id, 'status' => PackageStatus::Ordered]);
        $packages['overdue']->update(['category_id' => $this->electrical->id, 'external_reference' => 'PR-1']);

        $this->assertSame([$packages['overdue']->id, $packages['late']->id], $this->idsFor(['at_risk' => 'true', 'category_id' => $this->electrical->id]));
        $this->assertSame([$packages['late']->id], $this->idsFor(['at_risk' => 'true', 'overdue' => 'false', 'category_id' => $this->electrical->id]));
        $this->assertSame([$packages['late']->id], $this->idsFor(['at_risk' => 'true', 'status' => 'ordered']));
        $this->assertSame([], $this->idsFor(['overdue' => 'true', 'status' => 'ordered']));
        $this->assertSame([$packages['overdue']->id], $this->idsFor(['overdue' => 'true', 'external_reference' => 'PR-1']));
        $this->assertSame([], $this->idsFor(['overdue' => 'true', 'updated_since' => '2027-03-11T00:00:00Z']));

        $seen = [];
        $cursor = null;

        do {
            $page = $this->getJson($this->listUrl(['at_risk' => 'true', 'per_page' => 1, 'cursor' => $cursor]), $this->headers)->assertOk();
            $this->assertCount(1, $page->json('data'));
            $seen[] = $page->json('data.0.id');
            $cursor = $page->json('next_cursor');
        } while ($cursor !== null);

        $this->assertSame($this->idsFor(['at_risk' => 'true']), $seen);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_a_wrong_or_empty_filter_is_refused_and_never_gives_every_package(array $query)
    {
        $this->addPackage('Cable');

        $this->getJson($this->listUrl($query), $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(array_keys($query));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidFilters(): array
    {
        return [
            'empty category' => [['category_id' => '']],
            'blank category' => [['category_id' => ' ']],
            'category as text' => [['category_id' => 'ELE']],
            'category zero' => [['category_id' => 0]],
            'category beyond any id' => [['category_id' => '99999999999999999999']],
            'categories as a list' => [['category_id' => [1]]],
            'empty overdue' => [['overdue' => '']],
            'another yes' => [['overdue' => 'yes']],
            'overdue as a list' => [['overdue' => ['true']]],
            'empty at risk' => [['at_risk' => '']],
            'a level instead of yes or no' => [['at_risk' => 'red']],
            'no such day' => [['updated_since' => 'yesterday-ish']],
            'a year the database has not' => [['updated_since' => '0000-01-01']],
        ];
    }

    public function test_the_filters_add_no_queries()
    {
        $this->packagesOfEveryRisk();
        $this->getJson($this->listUrl(), $this->headers)->assertOk();
        $plain = $this->countQueries($this->listUrl());

        $this->assertSame($plain, $this->countQueries($this->listUrl([
            'overdue' => 'false', 'at_risk' => 'true', 'updated_since' => '2027-01-01T00:00:00Z', 'status' => 'draft',
        ])));
    }

    /** A project has thousands of ids, and a package added after they were read would be missing. */
    public function test_only_the_risk_filters_look_the_risks_up_before_the_page()
    {
        $this->packagesOfEveryRisk();
        $isPage = fn (string $sql) => str_contains($sql, 'as flagged from "packages"');
        $isRisks = fn (string $sql) => str_contains($sql, 'owner_deactivated_at');

        $plain = $this->queriesOf($this->listUrl(['status' => 'draft']));
        $this->assertLessThan(array_find_key($plain, $isRisks), array_find_key($plain, $isPage));
        $this->assertStringNotContainsString('"id" in', (string) array_find($plain, $isPage));

        foreach (['overdue', 'at_risk'] as $filter) {
            $filtered = $this->queriesOf($this->listUrl([$filter => 'false']));
            $this->assertGreaterThan(array_find_key($filtered, $isRisks), array_find_key($filtered, $isPage));
        }
    }

    /**
     * One need date months away keeps a package without risk; the project has an owner and a buyer for it.
     *
     * @return array<string, Package>
     */
    private function packagesOfEveryRisk(): array
    {
        $fine = ['Required on site' => ['planned_date' => '2027-12-01', 'forecast_date' => '2027-06-01']];
        $overdue = ['Order placed' => ['planned_date' => '2027-03-01']];
        $packages = [
            'fine' => $this->addPackage('Fine', dates: $fine, hasPeople: true),
            'overdue' => $this->addPackage('Overdue', dates: [...$fine, ...$overdue], hasPeople: true),
            'overdue and flagged' => $this->addPackage('Overdue and flagged', dates: [...$fine, ...$overdue], hasPeople: true),
            'late' => $this->addPackage('Late', dates: ['Required on site' => ['planned_date' => '2027-04-01', 'forecast_date' => '2027-05-01']], hasPeople: true),
            'no dates' => $this->addPackage('No dates', hasPeople: true),
            'closed' => $this->addPackage('Closed and overdue', dates: $overdue),
        ];
        $packages['overdue and flagged']->forceFill(['risk_flag_reason' => 'Strike', 'risk_flagged_at' => now()])->save();
        $packages['closed']->update(['status' => PackageStatus::Closed]);

        return $packages;
    }

    /**
     * @param  array<string, array<string, string>>  $dates  per milestone name
     */
    private function addPackage(string $title, ?ProjectCategory $category = null, array $dates = [], bool $hasPeople = false): Package
    {
        $package = app(CreatePackage::class)->handle($this->project->fresh(), $title, $category);

        if ($hasPeople) {
            $package->forceFill(['owner_id' => $this->person->id, 'buyer_id' => $this->person->id])->save();
        }

        foreach ($dates as $milestone => $values) {
            PackageMilestone::factory()->for($package)->for($this->project->milestones()->where('name', $milestone)->firstOrFail())->create($values);
        }

        return $package;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function listUrl(array $query = []): string
    {
        return route('api.v1.projects.packages.index', ['project' => $this->project->id, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function idsFor(array $query): array
    {
        return $this->getJson($this->listUrl($query), $this->headers)->assertOk()->json('data.*.id');
    }

    private function countQueries(string $url): int
    {
        return count($this->queriesOf($url));
    }

    /**
     * @return list<string>
     */
    private function queriesOf(string $url): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url, $this->headers)->assertOk();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }
}
