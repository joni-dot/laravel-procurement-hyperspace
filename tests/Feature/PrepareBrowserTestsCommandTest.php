<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class PrepareBrowserTestsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_erase_any_other_database(): void
    {
        $user = User::factory()->create();
        config(['database.connections.pgsql.database' => 'hyperspace']);

        $this->artisan('app:prepare-browser-tests')->assertFailed();

        $this->assertModelExists($user);
    }

    public function test_it_refuses_when_the_owner_connection_points_at_another_database(): void
    {
        $user = User::factory()->create();
        // A database that doesn't exist, so nothing real could be erased even if the check failed.
        config(['database.connections.owner.url' => 'pgsql://nobody@127.0.0.1:1/not_the_testing_database']);
        $this->forgetOwnerConnection();

        $this->artisan('app:prepare-browser-tests')
            ->expectsOutputToContain('Refusing to continue')
            ->assertFailed();

        $this->assertModelExists($user);
    }

    public function test_it_refuses_a_database_named_almost_like_a_qa_database(): void
    {
        $user = User::factory()->create();

        foreach (['qa', 'qa_', 'qa_Bad', 'qa_a-b', 'xqa_a', 'qa_a; drop'] as $name) {
            config(['database.connections.pgsql.database' => $name]);
            config(['database.connections.owner.url' => "pgsql://nobody@127.0.0.1:1/{$name}"]);
            $this->forgetOwnerConnection();

            $this->artisan('app:prepare-browser-tests')
                ->expectsOutputToContain('Refusing to continue')
                ->assertFailed();
        }

        $this->assertModelExists($user);
    }

    public function test_it_erases_a_qa_database(): void
    {
        $user = User::factory()->create();
        config(['database.connections.pgsql.database' => 'qa_probe']);
        // Nothing listens there, so the erasing fails at once; reaching it shows the check let the database through.
        config(['database.connections.owner.url' => 'pgsql://nobody@127.0.0.1:1/qa_probe']);
        $this->forgetOwnerConnection();

        try {
            Artisan::call('app:prepare-browser-tests');
            $this->fail('The command should have tried to erase the QA database.');
        } catch (QueryException) {
            $this->assertStringNotContainsString('Refusing to continue', Artisan::output());
        }

        $this->assertModelExists($user);
    }

    public function test_it_refuses_an_impossible_number_of_copies(): void
    {
        $user = User::factory()->create();
        config(['database.connections.pgsql.database' => 'testing']);
        // Nothing listens there, so nothing real could be erased even if the check failed.
        config(['database.connections.owner.url' => 'pgsql://nobody@127.0.0.1:1/testing']);
        $this->forgetOwnerConnection();

        foreach (['0', '10', '-1', '2; drop', ''] as $copies) {
            $this->artisan('app:prepare-browser-tests', ['--copies' => $copies])
                ->expectsOutputToContain('--copies is a number from 1 to 9')
                ->assertFailed();
        }

        $this->assertModelExists($user);
    }

    public function test_it_makes_no_copies_of_a_qa_database(): void
    {
        $user = User::factory()->create();
        config(['database.connections.pgsql.database' => 'qa_probe']);
        config(['database.connections.owner.url' => 'pgsql://nobody@127.0.0.1:1/qa_probe']);
        $this->forgetOwnerConnection();

        $this->artisan('app:prepare-browser-tests', ['--copies' => 2])
            ->expectsOutputToContain('only the "testing" database can have copies')
            ->assertFailed();

        $this->assertModelExists($user);
    }

    public function test_it_refuses_to_run_outside_the_testing_environment(): void
    {
        $user = User::factory()->create();
        $this->app['env'] = 'local';

        $this->artisan('app:prepare-browser-tests')->assertFailed();

        $this->assertModelExists($user);
    }

    /**
     * The owner connection opened by the test's migrations still points at the real test database;
     * without forgetting it, the command would erase that one instead of failing at the address above.
     */
    private function forgetOwnerConnection(): void
    {
        DB::purge('owner');
    }
}
