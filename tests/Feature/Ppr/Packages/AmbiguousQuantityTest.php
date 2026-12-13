<?php

namespace Tests\Feature\Ppr\Packages;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\RefreshDatabase;
use Tests\Concerns\SendsFormVersions;
use Tests\TestCase;

/**
 * A quantity like "2,125" could be two thousand one hundred and twenty-five, or two with three decimals.
 * It is refused rather than guessed, and the form's two buttons send which one the person meant.
 */
class AmbiguousQuantityTest extends TestCase
{
    use RefreshDatabase, SendsFormVersions;

    private const string AMBIGUOUS_MESSAGE = 'Is this a thousand or a number with three decimals? Type thousands without a separator, e.g. 1000.';

    private Project $project;

    private ProjectCategory $category;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = User::factory()->create();
        $this->project = Project::factory()->withMember($manager, ProjectRole::ProjectManager)->create();
        $this->category = ProjectCategory::factory()->for($this->project)->create();
        $this->package = app(CreatePackage::class)->handle($this->project->fresh(), 'Cable', $this->category);
        $this->actingAs($manager);
    }

    public function test_an_ambiguous_quantity_without_a_chosen_meaning_is_refused()
    {
        foreach (['2,125', '2.125', '1,000'] as $typed) {
            $this->save(['quantity' => $typed])->assertSessionHasErrors(['quantity' => __(self::AMBIGUOUS_MESSAGE)]);
        }

        $this->assertNull($this->package->fresh()?->quantity);
    }

    public function test_a_negative_quantity_that_looks_ambiguous_is_told_what_is_really_wrong()
    {
        // Either reading is below zero, so asking which one was meant would only lead to a second refusal.
        $response = $this->save(['quantity' => '-2,125']);

        $response->assertSessionHasErrors('quantity');
        $this->assertNotContains(__(self::AMBIGUOUS_MESSAGE), session('errors')->get('quantity'));
        $this->assertNull($this->package->fresh()?->quantity);
    }

    public function test_save_as_thousands_saves_the_number_without_its_separator()
    {
        foreach (['2,125' => '2125.000', '2.125' => '2125.000', '12,250' => '12250.000'] as $typed => $saved) {
            $this->save(['quantity' => $typed, 'quantity_meaning' => 'thousands'])->assertSessionHasNoErrors();

            $this->assertSame($saved, $this->package->fresh()?->quantity);
        }
    }

    public function test_save_as_decimals_saves_the_number_with_three_decimals()
    {
        foreach (['2,125' => '2.125', '1.500' => '1.500'] as $typed => $saved) {
            $this->save(['quantity' => $typed, 'quantity_meaning' => 'decimals'])->assertSessionHasNoErrors();

            $this->assertSame($saved, $this->package->fresh()?->quantity);
        }
    }

    public function test_a_chosen_meaning_changes_nothing_when_the_quantity_is_not_ambiguous()
    {
        foreach (['2,25' => '2.250', '1000' => '1000.000', '0,125' => '0.125'] as $typed => $saved) {
            foreach (['thousands', 'decimals'] as $meaning) {
                $this->save(['quantity' => $typed, 'quantity_meaning' => $meaning])->assertSessionHasNoErrors();

                $this->assertSame($saved, $this->package->fresh()?->quantity);
            }
        }

        // Numbers with thousands separators that can't be decimals are still refused, whatever the meaning.
        $this->save(['quantity' => '1.234,5', 'quantity_meaning' => 'thousands'])->assertSessionHasErrors('quantity');
    }

    public function test_an_unknown_meaning_is_refused()
    {
        foreach (['hundreds', ['thousands']] as $meaning) {
            $this->save(['quantity' => '2,125', 'quantity_meaning' => $meaning])->assertSessionHasErrors('quantity_meaning');
        }

        $this->assertNull($this->package->fresh()?->quantity);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function save(array $fields): TestResponse
    {
        return $this->put(route('projects.packages.update', [$this->project, $this->package]), [
            ...$this->packageFormVersion($this->package), 'title' => 'Cable', 'category_id' => $this->category->id, 'status' => 'draft', ...$fields,
        ]);
    }
}
