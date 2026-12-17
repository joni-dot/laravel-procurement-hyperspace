<?php

namespace Tests\Feature;

use App\Database\SquashedMigrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClassConstant;
use RuntimeException;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Each module's tables come from one migration squashed from older ones. A database those older ones
 * built (a development copy, an installation of an earlier version) must keep its tables and data.
 */
class SquashedMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const array REPLACED = ['2026_01_01_000000_create_old_things', '2026_01_02_000000_add_more_to_old_things'];

    public function test_a_new_database_builds_its_tables()
    {
        $this->assertFalse(SquashedMigrations::alreadyRan(self::REPLACED));
    }

    public function test_a_database_that_ran_every_older_migration_keeps_what_it_has()
    {
        $this->recordAsRan(self::REPLACED);

        $this->assertTrue(SquashedMigrations::alreadyRan(self::REPLACED));
    }

    public function test_a_database_that_ran_only_some_of_them_is_refused()
    {
        $this->recordAsRan([self::REPLACED[0]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Update to commit '.SquashedMigrations::LAST_COMMIT_WITH_OLD_MIGRATIONS.' first');

        SquashedMigrations::alreadyRan(self::REPLACED);
    }

    /**
     * Rolling a squashed migration back on a database the older ones built must not drop tables it never
     * created: it only removes its own record, and the tables and their data stay.
     */
    public function test_rolling_back_on_a_database_the_older_migrations_built_keeps_its_tables()
    {
        $migrations = [
            'database/migrations/0001_01_01_000000_create_core_tables.php' => 'users',
            'app/Modules/Srm/Database/Migrations/0001_01_01_000100_create_supplier_tables.php' => 'suppliers',
            'app/Modules/Ppr/Database/Migrations/0001_01_01_000200_create_project_tables.php' => 'packages',
        ];

        foreach ($migrations as $file => $table) {
            $migration = require base_path($file);
            assert($migration instanceof Migration);

            $this->asOwnerAndUndone(function () use ($migration, $table) {
                $this->recordAsRan((new ReflectionClassConstant($migration, 'REPLACES'))->getValue());

                $migration->down();

                $this->assertTrue(Schema::hasTable($table), "{$table} was dropped");
            });
        }
    }

    /**
     * Runs $test as the database owner (who may drop tables) inside a transaction that is always undone. The
     * lock timeout makes a drop fail at once instead of waiting for this test's own open transaction.
     */
    private function asOwnerAndUndone(callable $test): void
    {
        $owner = DB::connection('owner');
        $default = DB::getDefaultConnection();
        $owner->beginTransaction();
        $owner->statement("SET LOCAL lock_timeout = '2s'");
        DB::setDefaultConnection('owner');

        try {
            $test();
        } finally {
            DB::setDefaultConnection($default);
            $owner->rollBack();
        }
    }

    /** @param  list<string>  $migrations */
    private function recordAsRan(array $migrations): void
    {
        DB::table('migrations')->insert(array_map(fn (string $migration) => ['migration' => $migration, 'batch' => 1], $migrations));
    }
}
