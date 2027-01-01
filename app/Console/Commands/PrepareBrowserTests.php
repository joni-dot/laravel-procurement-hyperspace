<?php

namespace App\Console\Commands;

use Database\Seeders\BrowserTestSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\ConfigurationUrlParser;

class PrepareBrowserTests extends Command
{
    protected $signature = 'app:prepare-browser-tests';

    protected $description = 'Empty the testing database (or a QA database) and fill it with the browser test data';

    /** The browser tests' database, or a QA tester's own copy (bin/agents/qa-app). */
    private const ERASABLE_DATABASE = '/^(testing|qa_[a-z0-9]{1,20})$/D';

    public function handle(): int
    {
        if (! $this->isUsingTheTestingDatabase()) {
            $this->components->error('Refusing to continue: this erases the database, so it only runs in the testing environment on the "testing" database or a QA database (qa_<name>).');

            return self::FAILURE;
        }

        return $this->call('migrate:fresh', [
            '--database' => 'owner',
            '--force' => true,
            '--seed' => true,
            '--seeder' => BrowserTestSeeder::class,
        ]);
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

    /**
     * The database a connection is set up for, with a connection URL (which wins) taken into account.
     */
    private function configuredDatabase(string $connection): mixed
    {
        $config = (new ConfigurationUrlParser)->parseConfiguration((array) config("database.connections.{$connection}"));

        return $config['database'] ?? null;
    }
}
