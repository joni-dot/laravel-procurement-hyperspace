<?php

namespace Tests\Feature\Sourcing;

use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Models\Project;
use App\Modules\Sourcing\Models\PackageSupplier;
use Tests\Concerns\AssertsPlainFormMessages;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Messages of a package's suppliers name the quote status as the page does, in plain words (README "Forms").
 */
class FormMessagesTest extends TestCase
{
    use AssertsPlainFormMessages, RefreshDatabase;

    public function test_package_supplier_messages_name_the_quote_status()
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['number_includes_category' => false]);
        $package = app(CreatePackage::class)->handle($project, 'Cable', null);
        $candidate = PackageSupplier::factory()->for($package)->create();

        $this->assertPlainMessage(
            $this->post(route('projects.packages.suppliers.store', [$project, $package]), ['supplier_id' => $candidate->supplier_id, 'status' => 'nonsense']),
            'status', 'Choose a quote status from the list.',
        );
        $this->assertPlainMessage(
            $this->put(route('projects.packages.suppliers.update', [$project, $package, $candidate]), ['status' => 'nonsense']),
            'status', 'Choose a quote status from the list.',
        );
    }
}
