<?php

namespace Tests\Feature\Ppr\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Modules\Ppr\Actions\Packages\AddOpenPackage;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Other systems add packages to the projects an admin picked (README "API for other systems"). Each comes with the
 * other system's own reference, so a request sent again after a timeout never adds the package twice: a package
 * number, once given, is never taken back.
 */
class PackageAddApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private Project $project;

    private ProjectCategory $electrical;

    private ApiClient $client;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-10 12:00:00');
        $this->setUpPassportKeys();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100', 'number_includes_category' => true]);
        $this->electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE', 'name' => 'Electrical']);
        $this->client = $this->createApiClient([ProjectApiAccess::SCOPE, ProjectApiAccess::WRITE_SCOPE]);
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_without_a_token_or_with_one_scope_alone_nothing_is_added()
    {
        $readOnly = $this->createApiClient([ProjectApiAccess::SCOPE]);
        app(ProjectApiAccess::class)->replace($readOnly, [$this->project->id]);

        $this->postJson($this->url(), $this->fields())->assertUnauthorized();
        $this->postJson($this->url(), $this->fields(), ['Authorization' => 'Bearer '.$this->accessTokenFor($readOnly)])->assertForbidden();
        $this->postJson($this->url(), $this->fields(), ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client, ProjectApiAccess::WRITE_SCOPE)])->assertForbidden();

        $this->assertSame(0, Package::query()->count());
    }

    public function test_a_package_is_added_only_to_a_picked_project()
    {
        $notPicked = Project::factory()->create();
        $foreign = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Project::factory()->create());

        foreach ([$notPicked->id, $foreign->id, 999999] as $project) {
            // Not found comes before any message about the fields, which could tell the project exists.
            foreach ([$this->fields(), []] as $fields) {
                $this->postJson("/api/v1/projects/{$project}/packages", $fields, $this->headers)
                    ->assertNotFound()
                    ->assertExactJson(['message' => 'Not found.']);
            }
        }

        app(ProjectApiAccess::class)->replace($this->client, []);
        $this->postJson($this->url(), $this->fields(), $this->headers)->assertNotFound();
        $this->assertSame(0, Package::query()->count());
    }

    public function test_a_package_is_added_with_every_field_and_answered_like_reading_it()
    {
        $response = $this->postJson($this->url(), [
            'title' => 'Main transformer', 'external_reference' => 'PR-4711', 'category_id' => $this->electrical->id, 'description' => 'Oil-filled',
            'status' => 'planned', 'purchase_type' => 'equipment', 'quantity' => 2.125, 'unit' => 'pcs',
        ], $this->headers)
            ->assertCreated()
            ->assertJsonPath('data.number', 'P100-ELE-0001')
            ->assertJsonPath('data.external_reference', 'PR-4711')
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.title', 'Main transformer')
            ->assertJsonPath('data.category.code', 'ELE')
            ->assertJsonPath('data.description', 'Oil-filled')
            ->assertJsonPath('data.status', 'planned')
            ->assertJsonPath('data.purchase_type', 'equipment')
            ->assertJsonPath('data.quantity', 2.125)
            ->assertJsonPath('data.unit', 'pcs');

        $location = (string) $response->headers->get('Location');
        $this->assertSame(route('api.v1.projects.packages.show', [$this->project->id, $response->json('data.id')]), $location);
        $this->assertSame($this->getJson($location, $this->headers)->json(), $response->json());
    }

    public function test_the_title_and_the_reference_are_enough_when_the_number_shows_no_category()
    {
        $this->postJson($this->url(), ['title' => 'Cables', 'external_reference' => 'PR-1'], $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['category_id' => 'Choose a category. It is part of the package number.']);

        $this->project->forceFill(['number_includes_category' => false])->save();
        $this->postJson($this->url(), ['title' => 'Cables', 'external_reference' => 'PR-1'], $this->headers)
            ->assertCreated()
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.status', 'draft');
        $this->postJson($this->url(), [], $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['title', 'external_reference']);
    }

    public function test_a_sub_package_gets_the_next_number_below_its_parent_and_its_category_unless_one_is_sent()
    {
        $mechanical = ProjectCategory::factory()->for($this->project)->create(['code' => 'MEC']);
        $parent = $this->addPackage('Main transformer');

        foreach ([
            [[], '.01', 'ELE'],
            [['category_id' => $mechanical->id], '.02', 'MEC'],
            [['category_id' => null], '.03', null],
        ] as $index => [$fields, $number, $category]) {
            $this->postJson($this->url(), ['title' => 'Part', 'external_reference' => "PR-{$index}", 'parent_id' => $parent->id, ...$fields], $this->headers)
                ->assertCreated()
                ->assertJsonPath('data.number', $parent->number.$number)
                ->assertJsonPath('data.parent_id', $parent->id)
                ->assertJsonPath('data.category.code', $category);
        }
    }

    public function test_the_parent_and_the_category_must_be_of_the_same_project()
    {
        $elsewhere = Project::factory()->create();
        $package = app(CreatePackage::class)->handle($elsewhere->fresh(), 'Elsewhere', null);
        $category = ProjectCategory::factory()->for($elsewhere)->create();

        $this->postJson($this->url(), $this->fields(['parent_id' => $package->id, 'category_id' => $category->id]), $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['parent_id' => 'This package is not part of the project.', 'category_id' => 'This category is not part of the project.']);
        $this->assertSame(0, $this->project->packages()->count());
    }

    /** Laravel's integer rule takes "+2" too. */
    public function test_an_id_sent_as_text_is_the_same_id()
    {
        $parent = $this->addPackage('Main transformer');
        $last = (int) AuditEntry::query()->max('id');

        $this->postJson($this->url(), $this->fields(['parent_id' => "+{$parent->id}", 'category_id' => "+{$this->electrical->id}"]), $this->headers)
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $parent->id)
            ->assertJsonPath('data.category.id', $this->electrical->id);

        $changes = AuditEntry::query()->where('id', '>', $last)->sole()->changes;
        $this->assertSame([[null, $parent->id], [null, $this->electrical->id]], [$changes['parent_id'], $changes['category_id']]);
    }

    /** Laravel's integer rule reads true as 1. */
    public function test_true_is_not_an_id()
    {
        $this->postJson($this->url(), $this->fields(['parent_id' => true, 'category_id' => true]), $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['parent_id' => 'Send a number, not true or false.', 'category_id' => 'Send a number, not true or false.']);
    }

    /** The fields are checked before anything is locked, so someone may remove the category in between. */
    public function test_a_parent_or_category_gone_after_the_check_is_refused_like_an_unknown_one()
    {
        $removed = ProjectCategory::factory()->for($this->project)->create();
        $removed->delete();
        $elsewhere = Package::factory()->for(Project::factory())->create();

        foreach (['category_id' => $removed->id, 'parent_id' => $elsewhere->id] as $field => $id) {
            try {
                app(AddOpenPackage::class)->handle($this->project, $this->fields([$field => $id]));
                $this->fail("{$field} was not refused.");
            } catch (ValidationException $exception) {
                $this->assertSame([$field], array_keys($exception->errors()));
            }
        }
        $this->assertSame(0, $this->project->packages()->count());
    }

    /** The numbering can change after the fields were checked; what counts is what it is when the number is given. */
    public function test_a_category_the_numbers_need_since_the_check_is_asked_for()
    {
        $this->project->forceFill(['number_includes_category' => false])->save();
        $asChecked = $this->project->fresh();
        $this->project->forceFill(['number_includes_category' => true])->save();
        $parent = $this->addPackage('Main transformer');

        foreach ([[], ['category_id' => null]] as $category) {
            try {
                app(AddOpenPackage::class)->handle($asChecked, ['title' => 'Cables', 'external_reference' => 'PR-1', ...$category]);
                $this->fail('A package without the category its number needs was added.');
            } catch (ValidationException $exception) {
                $this->assertSame(['category_id' => ['Choose a category. It is part of the package number.']], $exception->errors());
            }
        }
        $this->assertSame(1, $this->project->packages()->count());

        // A sub-package's number never shows a category.
        app(AddOpenPackage::class)->handle($asChecked, ['title' => 'Part', 'external_reference' => 'PR-1', 'parent_id' => $parent->id, 'category_id' => null]);
    }

    public function test_nothing_is_added_below_a_finished_package()
    {
        config(['app.debug' => false]);
        $top = $this->addPackage('Main transformer');
        $below = $this->addPackage('Core', $top);

        foreach ([PackageStatus::Closed, PackageStatus::Cancelled] as $status) {
            $top->forceFill(['status' => $status])->save();

            foreach ([$top, $below] as $parent) {
                $this->postJson($this->url(), $this->fields(['parent_id' => $parent->id]), $this->headers)
                    ->assertConflict()
                    ->assertExactJson(['message' => "Nothing can be added below package {$parent->number}: it, or a package above it, is closed or cancelled. Open it again in the app first."]);
            }
        }

        $this->assertSame(2, Package::query()->count());
    }

    public function test_the_same_reference_again_adds_nothing()
    {
        $this->postJson($this->url(), $this->fields(), $this->headers)->assertCreated();
        $this->postJson($this->url(), $this->fields(), $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['external_reference' => 'Another package of this project already has this reference.']);

        // Spaces around it are trimmed, so it is still the same one.
        $this->postJson($this->url(), $this->fields(['external_reference' => ' PR-4711 ']), $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['external_reference']);

        $this->assertSame(1, Package::query()->count());
        $this->assertSame(1, $this->project->fresh()?->last_package_number, 'A refused request uses up no number.');

        // Another project may use the same reference.
        $other = Project::factory()->create();
        app(ProjectApiAccess::class)->replace($this->client, [$this->project->id, $other->id]);
        $this->postJson("/api/v1/projects/{$other->id}/packages", ['title' => 'Pump', 'external_reference' => 'PR-4711', 'category_id' => ProjectCategory::factory()->for($other)->create()->id], $this->headers)->assertCreated();
    }

    /**
     * Two requests at once both pass the check before either has saved; the database refuses the second.
     */
    public function test_a_reference_taken_while_saving_is_refused_like_any_taken_reference()
    {
        Queue::fake();
        $raced = false;
        Package::creating(function () use (&$raced): void {
            if (! $raced) {
                $raced = true;
                Package::factory()->for($this->project)->create(['external_reference' => 'PR-4711']);
            }
        });

        $this->postJson($this->url(), $this->fields(), $this->headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['external_reference' => 'Another package of this project already has this reference.']);

        $this->assertTrue($raced);
        $this->assertNull($this->project->fresh()?->last_package_number);
        Queue::assertNotPushed(CheckProjectRisks::class);
    }

    /**
     * People adding sub-packages lock the project and then the parent (AssignPackageNumber). The other way round, a
     * person and a system adding below the same package could wait for each other until the database stops one.
     */
    public function test_the_project_is_locked_before_the_parent_as_in_the_app()
    {
        $parent = $this->addPackage('Main transformer');
        DB::enableQueryLog();
        $this->postJson($this->url(), $this->fields(['parent_id' => $parent->id]), $this->headers)->assertCreated();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $locked = array_values(array_filter(array_map(
            fn (string $sql) => preg_match('/from "(\w+)".* for update$/', $sql, $matches) === 1 ? $matches[1] : null,
            $queries,
        )));
        $this->assertSame(['projects', 'packages'], array_slice($locked, 0, 2));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('invalidFields')]
    public function test_a_field_with_a_wrong_value_is_refused(array $fields, string $field)
    {
        $this->postJson($this->url(), $this->fields($fields), $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);
        $this->assertSame(0, Package::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidFields(): array
    {
        return [
            'no title' => [['title' => null], 'title'],
            'title too long' => [['title' => str_repeat('a', 201)], 'title'],
            'no reference' => [['external_reference' => null], 'external_reference'],
            'empty reference' => [['external_reference' => '  '], 'external_reference'],
            'reference too long' => [['external_reference' => str_repeat('a', 101)], 'external_reference'],
            'reference as a number' => [['external_reference' => 4711], 'external_reference'],
            'reference as a list' => [['external_reference' => ['PR-1']], 'external_reference'],
            'unknown parent' => [['parent_id' => 999999], 'parent_id'],
            'parent as text' => [['parent_id' => 'P100-0001'], 'parent_id'],
            'parent as a list' => [['parent_id' => [1]], 'parent_id'],
            'parent beyond any id' => [['parent_id' => 1e30], 'parent_id'],
            'category as text' => [['category_id' => 'ELE'], 'category_id'],
            'no status' => [['status' => null], 'status'],
            'unknown status' => [['status' => 'lost'], 'status'],
            'closed' => [['status' => 'closed'], 'status'],
            'cancelled' => [['status' => 'cancelled'], 'status'],
            'unknown purchase type' => [['purchase_type' => 'gift'], 'purchase_type'],
            'quantity zero' => [['quantity' => 0], 'quantity'],
            'quantity with a comma' => [['quantity' => '2,5'], 'quantity'],
            'unit too long' => [['unit' => str_repeat('a', 21)], 'unit'],
            'description too long' => [['description' => str_repeat('a', 5001)], 'description'],
        ];
    }

    public function test_every_key_that_is_not_a_writable_field_is_refused_and_nothing_is_added()
    {
        foreach ([
            'notes' => 'Internal', 'owner_id' => 1, 'buyer_id' => 1, 'number' => 'X-1', 'number_path' => [9], 'project_id' => 1, 'company_id' => 1,
            'risk_flag_reason' => 'Strike', 'flagged' => true, 'milestones' => [], 'id' => 5, 'titel' => 'Typo',
        ] as $key => $value) {
            $this->postJson($this->url(), $this->fields([$key => $value]), $this->headers)
                ->assertUnprocessable()
                ->assertOnlyJsonValidationErrors([$key => "This field can't be set through the API."]);
        }
        $this->postJson($this->url().'?unit=pcs', $this->fields(), $this->headers)->assertUnprocessable()->assertOnlyJsonValidationErrors(['unit']);

        $this->assertSame(0, Package::query()->count());
    }

    public function test_the_audit_log_has_one_entry_with_every_field_under_the_api_client()
    {
        $last = (int) AuditEntry::query()->max('id');
        $id = $this->postJson($this->url(), $this->fields(['description' => 'Secret text', 'quantity' => 2, 'unit' => 'pcs', 'status' => 'planned']), $this->headers)
            ->assertCreated()->json('data.id');

        $entry = AuditEntry::query()->where('id', '>', $last)->sole();
        $this->assertSame(['ppr.package', 'created', $id], [$entry->subject_type, $entry->event, $entry->getAttribute('package_id')]);
        $this->assertSame([AuditActor::API_CLIENT, null, $this->client->id], [$entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id]);
        $this->assertSame([null, 'PR-4711'], $entry->changes['external_reference']);
        $this->assertSame([null, 'planned'], $entry->changes['status']);
        $this->assertSame([null, 'pcs'], $entry->changes['unit']);
        $this->assertArrayHasKey('quantity', $entry->changes);
        $this->assertStringNotContainsString('Secret text', (string) json_encode($entry->changes));
    }

    public function test_adding_queues_one_risk_check_that_leaves_nobody_out()
    {
        Queue::fake();
        $id = $this->postJson($this->url(), $this->fields(), $this->headers)->assertCreated()->json('data.id');

        Queue::assertPushed(CheckProjectRisks::class, 1);
        Queue::assertPushed(CheckProjectRisks::class, fn (CheckProjectRisks $job) => $job->projectId === $this->project->id
            && $job->changedById === null && $job->savedPackageIds === [$id]);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_packages_in_the_project()
    {
        $parent = $this->addPackage('Main transformer');
        // The first call also records when the client was last used; counting starts after it.
        $this->postJson($this->url(), $this->fields(['parent_id' => $parent->id, 'external_reference' => 'PR-0']), $this->headers)->assertCreated();
        $count = function (string $reference) use ($parent): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->postJson($this->url(), $this->fields(['parent_id' => $parent->id, 'external_reference' => $reference]), $this->headers)->assertCreated();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = $count('PR-1');

        foreach (range(1, 10) as $number) {
            $this->addPackage("Part {$number}", $parent);
        }

        $this->assertSame($few, $count('PR-2'));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function fields(array $fields = []): array
    {
        return ['title' => 'Main transformer', 'external_reference' => 'PR-4711', 'category_id' => $this->electrical->id, ...$fields];
    }

    private function addPackage(string $title, ?Package $parent = null): Package
    {
        return app(CreatePackage::class)->handle($this->project->fresh(), $title, $this->electrical, $parent);
    }

    private function url(): string
    {
        return "/api/v1/projects/{$this->project->id}/packages";
    }
}
