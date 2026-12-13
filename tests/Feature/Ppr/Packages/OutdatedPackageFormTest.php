<?php

namespace Tests\Feature\Ppr\Packages;

use App\Forms\FormVersion;
use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Forms\PackageEditForm;
use App\Modules\Ppr\Http\Requests\Packages\UpdatePackageRequest;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Routing\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A package form opened before someone else saved (another person, another tab, or the same form brought back
 * with Back) must not write its old values over the newer ones.
 */
class OutdatedPackageFormTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $admin;

    private Project $project;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->project = Project::factory()->withDefaultMilestones()->withMember($this->manager, ProjectRole::ProjectManager)->create(['code' => 'P100']);
        $electrical = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE']);
        $this->package = app(CreatePackage::class)->handle($this->project->fresh(), 'Transformer', $electrical);
    }

    public function test_a_package_saved_from_an_outdated_form_is_refused_and_changes_nothing()
    {
        $managersForm = $this->openEditForm($this->manager);
        $adminsForm = $this->openEditForm($this->admin);

        $this->actingAs($this->admin)
            ->put($this->updateUrl(), [...$adminsForm, 'status' => 'ordered', 'description' => 'Scope by the admin'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->manager)
            ->put($this->updateUrl(), [...$managersForm, 'notes' => 'Manager note'])
            ->assertSessionHasErrors(['form_version' => __('This package has changed since this form was opened. Reload the page to see the latest version, then make your changes again.')]);

        $this->assertDatabaseHas('packages', ['id' => $this->package->id, 'status' => 'ordered', 'description' => 'Scope by the admin', 'notes' => null]);
    }

    public function test_a_package_form_brought_back_after_its_own_save_is_refused()
    {
        $form = $this->openEditForm($this->manager);
        $this->put($this->updateUrl(), [...$form, 'status' => 'tendering', 'notes' => 'First save'])->assertSessionHasNoErrors();

        $this->put($this->updateUrl(), [...$form, 'description' => 'Added after Back'])->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('packages', ['id' => $this->package->id, 'status' => 'tendering', 'notes' => 'First save', 'description' => null]);
    }

    public function test_a_package_saved_from_a_current_form_goes_through()
    {
        $this->actingAs($this->admin)->put($this->updateUrl(), [...$this->openEditForm($this->admin), 'status' => 'ordered'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->put($this->updateUrl(), [...$this->openEditForm($this->manager), 'notes' => 'Manager note'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('packages', ['id' => $this->package->id, 'status' => 'ordered', 'notes' => 'Manager note']);
    }

    public function test_a_package_saved_without_the_form_version_is_refused()
    {
        $form = $this->openEditForm($this->manager);
        unset($form['form_version']);

        $this->put($this->updateUrl(), [...$form, 'notes' => 'No version'])->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('packages', ['id' => $this->package->id, 'notes' => null]);
    }

    public function test_dates_saved_from_an_outdated_form_are_refused_and_change_nothing()
    {
        $managersForm = $this->openDatesForm($this->manager);
        $adminsForm = $this->openDatesForm($this->admin);

        $this->actingAs($this->admin)
            ->put($this->datesUrl(), $this->withForecast($adminsForm, '2027-03-01'))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->manager)
            ->put($this->datesUrl(), $this->withForecast($managersForm, '2027-04-01'))
            ->assertSessionHasErrors(['form_version' => __('These dates have changed since this form was opened. Reload the page to see the latest version, then make your changes again.')]);

        $this->assertDatabaseHas('package_milestones', ['package_id' => $this->package->id, 'forecast_date' => '2027-03-01']);
    }

    public function test_dates_saved_from_a_current_form_go_through_and_without_a_version_are_refused()
    {
        $this->put($this->datesUrl(), $this->withForecast($this->openDatesForm($this->manager), '2027-03-01'))->assertSessionHasNoErrors();
        $this->put($this->datesUrl(), $this->withForecast($this->openDatesForm($this->manager), '2027-04-01'))->assertSessionHasNoErrors();

        $form = $this->openDatesForm($this->manager);
        unset($form['form_version']);
        $this->put($this->datesUrl(), $this->withForecast($form, '2027-05-01'))->assertSessionHasErrors('form_version');

        $this->assertDatabaseHas('package_milestones', ['package_id' => $this->package->id, 'forecast_date' => '2027-04-01']);
    }

    public function test_dates_saved_after_the_milestones_were_reordered_are_refused()
    {
        // The form shows its rows in the order it was opened with; a new order would pair dates with other rows.
        $form = $this->openDatesForm($this->manager);
        $second = $this->project->milestones()->skip(1)->firstOrFail();
        $this->actingAs($this->admin)
            ->patch(route('projects.milestones.move', [$this->project, $second]), ['direction' => 'up'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->manager)
            ->put($this->datesUrl(), $this->withForecast($form, '2027-03-01'))
            ->assertSessionHasErrors('form_version');

        $this->assertDatabaseMissing('package_milestones', ['package_id' => $this->package->id]);
    }

    public function test_an_outdated_dates_form_is_told_so_rather_than_about_a_milestone_removed_meanwhile()
    {
        $form = $this->openDatesForm($this->manager);
        $removed = $this->project->milestones()->where('is_need_date', false)->firstOrFail();
        $this->actingAs($this->admin)
            ->delete(route('projects.milestones.destroy', [$this->project, $removed]))
            ->assertSessionHasNoErrors();

        $response = $this->actingAs($this->manager)->put($this->datesUrl(), $this->withForecast($form, '2027-03-01'));

        $response->assertSessionHasErrors(['form_version' => __('These dates have changed since this form was opened. Reload the page to see the latest version, then make your changes again.')]);
        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
    }

    public function test_an_outdated_package_form_is_told_so_rather_than_about_a_field_error()
    {
        $form = $this->openEditForm($this->manager);
        $this->actingAs($this->admin)->put($this->updateUrl(), [...$this->openEditForm($this->admin), 'notes' => 'Admin note'])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->put($this->updateUrl(), [...$form, 'title' => ''])->assertSessionHasErrors('form_version');

        $this->assertSame(['form_version'], array_keys(session('errors')->getBag('default')->getMessages()));
    }

    public function test_the_version_covers_every_field_the_form_saves()
    {
        $request = UpdatePackageRequest::create(route('projects.packages.update', [$this->project, $this->package]), 'PUT');
        $request->setUserResolver(fn () => $this->admin);
        $route = new Route('PUT', 'projects/{project}/packages/{package}', []);
        $route->parameters = ['project' => $this->project, 'package' => $this->package];
        $request->setRouteResolver(fn () => $route);

        // A field missing from the version could be changed by someone else without stopping an older form.
        // The meaning of an ambiguous quantity says only how to read the quantity; it isn't saved itself.
        $saved = array_values(array_diff(array_keys($request->rules()), [FormVersion::FIELD, 'quantity_meaning']));

        $this->assertEqualsCanonicalizing($saved, array_keys(PackageEditForm::values($this->package)));
    }

    /**
     * What the edit page sends back when saved unchanged.
     *
     * @return array<string, mixed>
     */
    private function openEditForm(User $user): array
    {
        $props = $this->propsOf($user, route('projects.packages.edit', [$this->project, $this->package]));
        $package = $props['package'];

        return [
            'title' => $package['title'],
            'category_id' => $package['categoryId'],
            'status' => $package['status'],
            'purchase_type' => $package['purchaseType'],
            'owner_id' => $package['ownerId'],
            'buyer_id' => $package['buyerId'],
            'quantity' => $package['quantity'],
            'unit' => $package['unit'],
            'description' => $package['description'],
            'notes' => $package['notes'],
            'form_version' => $props['formVersion'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function openDatesForm(User $user): array
    {
        $props = $this->propsOf($user, route('projects.packages.schedule.edit', [$this->project, $this->package]));

        return [
            'milestones' => array_map(fn (array $milestone) => [
                'id' => $milestone['id'],
                'planned_date' => $milestone['plannedDate'],
                'forecast_date' => $milestone['forecastDate'],
                'actual_date' => $milestone['actualDate'],
                'lead_days' => $milestone['leadDays'],
            ], $props['milestones']),
            'form_version' => $props['formVersion'],
        ];
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function withForecast(array $form, string $date): array
    {
        $form['milestones'][0]['forecast_date'] = $date;

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    private function propsOf(User $user, string $url): array
    {
        $props = [];

        $this->actingAs($user)->get($url)->assertInertia(function (AssertableInertia $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function updateUrl(): string
    {
        return route('projects.packages.update', [$this->project, $this->package]);
    }

    private function datesUrl(): string
    {
        return route('projects.packages.schedule.update', [$this->project, $this->package]);
    }
}
