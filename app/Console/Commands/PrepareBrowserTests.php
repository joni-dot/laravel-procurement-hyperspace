<?php

namespace App\Console\Commands;

use Database\Seeders\BrowserTestSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;

class PrepareBrowserTests extends Command
{
    protected $signature = 'app:prepare-browser-tests
        {--copies=1 : How many databases to fill: "testing", then copies of it named testing_browser_2 and so on}';

    protected $description = 'Empty the testing database (or a QA database) and fill it with the browser test data';

    /** The browser tests' database, or a QA tester's own copy (bin/agents/qa-app). */
    private const ERASABLE_DATABASE = '/^(testing|qa_[a-z0-9]{1,20})$/D';

    /** The only database that gets copies: one for each browser test worker (tests/Browser/serve.sh). */
    private const COPIED_DATABASE = 'testing';

    private const COPYING_CONNECTION = 'browser_test_copies';

    private const MOST_COPIES = 9;

    public function handle(): int
    {
        if (! $this->isUsingTheTestingDatabase()) {
            $this->components->error('Refusing to continue: this erases the database, so it only runs in the testing environment on the "testing" database or a QA database (qa_<name>).');

            return self::FAILURE;
        }

        $copies = filter_var($this->option('copies'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MOST_COPIES],
        ]);

        if ($copies === false || ($copies > 1 && $this->configuredDatabase('owner') !== self::COPIED_DATABASE)) {
            $this->components->error('Refusing to continue: --copies is a number from 1 to '.self::MOST_COPIES.', and only the "testing" database can have copies.');

            return self::FAILURE;
        }

        $filled = $this->call('migrate:fresh', [
            '--database' => 'owner',
            '--force' => true,
            '--seed' => true,
            '--seeder' => BrowserTestSeeder::class,
        ]);

        if ($filled === self::SUCCESS && $copies > 1) {
            $this->copyTestingDatabase($copies);
        }

        return $filled;
    }

    /**
     * Copying the filled database takes a moment; filling each one would take as long as the first. Only the
     * owner may create databases, and PostgreSQL copies one only while nobody is connected to it. So the
     * owner connects to another database, and ends the connections left on this one (a database client
     * somebody has open): everything in it was erased a moment ago anyway.
     */
    private function copyTestingDatabase(int $copies): void
    {
        DB::purge((string) config('database.default'));
        DB::purge('owner');

        config(['database.connections.'.self::COPYING_CONNECTION => [...$this->connectionSettings('owner'), 'database' => 'postgres']]);
        $owner = DB::connection(self::COPYING_CONNECTION);
        $appUser = $owner->getQueryGrammar()->wrap((string) ($this->connectionSettings((string) config('database.default'))['username'] ?? ''));

        foreach (range(2, $copies) as $number) {
            $copy = self::COPIED_DATABASE."_browser_{$number}";

            $owner->statement("DROP DATABASE IF EXISTS {$copy} WITH (FORCE)");
            $owner->select('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ?', [self::COPIED_DATABASE]);
            $owner->statement("CREATE DATABASE {$copy} TEMPLATE ".self::COPIED_DATABASE);
            // The rights inside the database are copied with it, the right to connect isn't (docker/pgsql/app-role.sql).
            $owner->statement("GRANT CONNECT ON DATABASE {$copy} TO {$appUser}");
        }

        DB::purge(self::COPYING_CONNECTION);
    }

    /**
     * The owner connection does the erasing and can have its own address (DB_OWNER_URL), so both
     * connections must really point at the same erasable database.
     */
    private function isUsingTheTestingDatabase(): bool
    {
        $database = $this->configuredDatabase((string) config('database.default'));

        return app()->environment('testing')
            && is_string($database)
            && preg_match(self::ERASABLE_DATABASE, $database) === 1
            && $this->configuredDatabase('owner') === $database;
    }

    private function configuredDatabase(string $connection): mixed
    {
        return $this->connectionSettings($connection)['database'] ?? null;
    }

    /**
     * What a connection is set up with, with a connection URL (which wins) taken into account.
     *
     * @return array<string, mixed>
     */
    private function connectionSettings(string $connection): array
    {
        return (new ConfigurationUrlParser)->parseConfiguration((array) config("database.connections.{$connection}"));
    }
}
