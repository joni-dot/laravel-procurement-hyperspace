<?php

namespace Tests\Feature\Ppr;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Models\PackageMilestone;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Tests\Concerns\AssertsPlainFormMessages;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * Messages of the project forms name each field the way the form labels it, in plain words, and whole-number
 * fields accept a leading zero (README "Forms").
 */
class FormMessagesTest extends TestCase
{
    use AssertsPlainFormMessages, RefreshDatabase, SendsFormVersions;

    private User $admin;

    private Project $project;

    private ProjectCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->project = Project::factory()->withDefaultMilestones()->create(['code' => 'P100']);
        $this->category = ProjectCategory::factory()->for($this->project)->create(['code' => 'ELE']);
        $this->actingAs($this->admin);
    }

    public function test_risk_warning_messages_name_the_fields_and_say_amber_must_warn_first()
    {
        foreach ([route('admin.risk-warnings.update'), route('projects.update', $this->project)] as $url) {
            $details = $url === route('admin.risk-warnings.update') ? [] : ['name' => 'Harbour', 'code' => 'P100'];
            $save = fn (string $amber, string $red) => $this->put($url, [...$details, 'risk_amber_days' => $amber, 'risk_red_days' => $red]);

            $this->assertPlainMessage($save('2,5', '3'), 'risk_amber_days', 'Amber below must be a whole number from -365 to 365.');
            $this->assertPlainMessage($save('14', '99999'), 'risk_red_days', 'Red below must be a whole number from -365 to 365.');
            $this->assertPlainMessage($save('-3', '0'), 'risk_amber_days', 'Amber below must be more days than Red below, so amber warns first.');
            $this->assertPlainMessage($save('5', '10'), 'risk_amber_days', 'Amber below must be more days than Red below, so amber warns first.');

            $save('014', '-03')->assertSessionHasNoErrors();
        }

        $this->assertSame([14, -3], [$this->project->refresh()->risk_amber_days, $this->project->risk_red_days]);
    }

    public function test_project_messages_say_codes_take_letters_and_digits()
    {
        $this->assertPlainMessage(
            $this->put(route('projects.update', $this->project), ['name' => 'Harbour', 'code' => 'BP-1', 'risk_amber_days' => 14, 'risk_red_days' => 3]),
            'code', 'Use only the letters A–Z and digits in the project code.',
        );
        $this->assertPlainMessage(
            $this->post(route('projects.store'), ['name' => 'Harbour', 'code' => '', 'manager_id' => User::factory()->deactivated()->create()->id]),
            'code', 'The project code field is required.',
        );
        $this->assertPlainMessage(
            $this->post(route('projects.store'), ['name' => 'Harbour', 'code' => 'H200', 'manager_id' => User::factory()->deactivated()->create()->id]),
            'manager_id', 'Choose a person from the list.',
        );
        $this->assertPlainMessage(
            $this->post(route('projects.categories.store', $this->project), ['code' => 'A-1', 'name' => 'Electrical']),
            'code', 'Use only the letters A–Z and digits in the code.',
        );
    }

    public function test_project_member_messages_name_the_person()
    {
        $this->assertPlainMessage(
            $this->post(route('projects.members.store', $this->project), ['user_id' => User::factory()->deactivated()->create()->id, 'role' => 'viewer']),
            'user_id', 'Choose a person from the list.',
        );
    }

    public function test_numbering_messages_name_the_fields_and_accept_a_leading_zero()
    {
        $update = route('projects.numbering.update', $this->project);
        $numbering = [
            'number_prefix' => 'PKG',
            'number_includes_project_code' => true,
            'number_includes_category' => true,
            'number_separator' => 'hyphen',
            'number_padding' => '4',
            'number_start' => '1',
            'sub_number_separator' => 'dot',
            'sub_number_padding' => '2',
        ];

        $this->assertPlainMessage($this->put($update, [...$numbering, 'number_prefix' => 'P-K G!']), 'number_prefix', 'Use only the letters A–Z and digits in the prefix.');
        $this->assertPlainMessage($this->put($update, [...$numbering, 'number_padding' => '9']), 'number_padding', 'Digits must be a whole number from 1 to 8.');
        $this->assertPlainMessage($this->put($update, [...$numbering, 'number_start' => '0']), 'number_start', 'First number must be a whole number from 1 to 999999.');
        $this->assertPlainMessage($this->put($update, [...$numbering, 'sub_number_padding' => '2,5']), 'sub_number_padding', 'Sub-package digits must be a whole number from 1 to 4.');

        $this->put($update, [...$numbering, 'number_padding' => '03', 'number_start' => '010', 'sub_number_padding' => '02'])->assertSessionHasNoErrors();

        $project = $this->project->refresh();
        $this->assertSame([3, 10, 2], [$project->number_padding, $project->number_start, $project->sub_number_padding]);
    }

    public function test_quick_add_says_a_removed_category_was_removed()
    {
        $removed = ProjectCategory::factory()->for($this->project)->create(['code' => 'TMP']);
        $removed->delete();

        $this->assertPlainMessage(
            $this->post(route('projects.packages.store', $this->project), ['title' => 'Cable', 'category_id' => $removed->id]),
            'category_id', 'This category was removed. Choose another one.',
        );

        $otherProjectsPackage = app(CreatePackage::class)->handle(Project::factory()->create(), 'Elsewhere', null);
        $this->assertPlainMessage(
            $this->post(route('projects.packages.store', $this->project), ['title' => 'Cable', 'category_id' => $this->category->id, 'parent_id' => $otherProjectsPackage->id]),
            'parent_id', 'This package is not part of the project.',
        );
    }

    public function test_package_edit_messages_name_the_fields()
    {
        $package = app(CreatePackage::class)->handle($this->project->fresh(), 'Cable', $this->category);
        $removed = ProjectCategory::factory()->for($this->project)->create(['code' => 'TMP']);
        $removed->delete();
        $save = fn (array $changes) => $this->put(route('projects.packages.update', [$this->project, $package]), [
            ...$this->packageFormVersion($package), 'title' => 'Cable', 'category_id' => $this->category->id, 'status' => 'draft', ...$changes,
        ]);

        $this->assertPlainMessage($save(['category_id' => $removed->id]), 'category_id', 'This category was removed. Choose another one.');
        $this->assertPlainMessage($save(['title' => '']), 'title', 'The title field is required.');
        $this->assertPlainMessage($save(['quantity' => '0.1234']), 'quantity', 'Use at most 3 decimals.');
    }

    public function test_a_quantity_out_of_range_gets_one_message_with_both_limits()
    {
        $package = app(CreatePackage::class)->handle($this->project->fresh(), 'Cable', $this->category);
        $save = fn (string $quantity) => $this->put(route('projects.packages.update', [$this->project, $package]), [
            ...$this->packageFormVersion($package), 'title' => 'Cable', 'category_id' => $this->category->id, 'status' => 'draft', 'quantity' => $quantity,
        ]);

        foreach (['0', '-5', '100000000000'] as $quantity) {
            $this->assertPlainMessage($save($quantity), 'quantity', 'Enter a quantity above 0, at most 99,999,999,999.');
        }

        $save('99999999999')->assertSessionHasNoErrors();
    }

    public function test_lead_time_messages_name_the_milestone_since_a_phone_scrolls_its_name_out_of_view()
    {
        $package = app(CreatePackage::class)->handle($this->project->fresh(), 'Cable', $this->category);
        [, $second, $third] = $this->project->milestones()->orderBy('position')->get(['id', 'name'])->all();
        $save = fn (array $rows) => $this->put(route('projects.packages.schedule.update', [$this->project, $package]), [
            ...$this->packageDatesFormVersion($package),
            'milestones' => array_map(fn (array $row) => ['planned_date' => null, 'forecast_date' => null, 'actual_date' => null, ...$row], $rows),
        ]);

        $otherProjectsMilestone = Project::factory()->withDefaultMilestones()->create()->milestones()->value('id');
        $response = $save([
            ['id' => $second->id, 'lead_days' => '3651'],
            ['id' => $third->id, 'lead_days' => '2,5'],
            ['id' => $otherProjectsMilestone, 'lead_days' => '-1'],
        ]);

        $this->assertPlainMessage($response, 'milestones.0.lead_days', "{$second->name}: enter a lead time between 0 and 3,650 days.");
        $this->assertPlainMessage($response, 'milestones.1.lead_days', "{$third->name}: enter the lead time as whole days.");
        // A milestone that isn't the project's has no name to give.
        $this->assertPlainMessage($response, 'milestones.2.lead_days', 'Enter a lead time between 0 and 3,650 days.');
    }

    public function test_lead_times_accept_a_leading_zero()
    {
        $package = app(CreatePackage::class)->handle($this->project->fresh(), 'Cable', $this->category);
        $second = $this->project->milestones()->orderBy('position')->skip(1)->value('id');

        $this->put(route('projects.packages.schedule.update', [$this->project, $package]), [
            ...$this->packageDatesFormVersion($package),
            'milestones' => [['id' => $second, 'planned_date' => null, 'forecast_date' => null, 'actual_date' => null, 'lead_days' => '07']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(7, PackageMilestone::query()->where('package_id', $package->id)->where('project_milestone_id', $second)->value('lead_days'));
    }

    public function test_notification_days_messages_say_what_to_type_and_accept_a_leading_zero()
    {
        $this->assertPlainMessage(
            $this->put(route('notification-days.update'), ['notification_days' => '2,5']),
            'notification_days', 'Type a whole number of days from 0 to 90.',
        );
        $this->assertPlainMessage(
            $this->put(route('notification-days.update'), ['notification_days' => '91']),
            'notification_days', 'Type a whole number of days from 0 to 90.',
        );

        $this->put(route('notification-days.update'), ['notification_days' => '07'])->assertSessionHasNoErrors();
        $this->assertSame(7, $this->admin->fresh()?->notification_days);
    }
}
