<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Parallel test processes must not share a database or a storage folder, or one process's test resets
 * another's data or flips its maintenance mode. CompanyIsolationTest checks the app user's rights in
 * whichever database the process uses.
 */
class ParallelTestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_process_has_a_database_and_a_storage_folder_of_its_own()
    {
        $token = ParallelTesting::token();

        if (! $token) {
            $this->markTestSkipped('Only in a parallel run (artisan test --parallel).');
        }

        $database = DB::connection()->getDatabaseName();

        $this->assertStringEndsWith("_{$token}", $database);
        $this->assertSame($database, DB::connection('owner')->getDatabaseName(), 'Migrations run in the same database.');
        $this->assertStringEndsWith("/framework/testing/parallel/{$token}", storage_path());
        $this->assertDirectoryExists(storage_path('framework/views'));
    }
}
