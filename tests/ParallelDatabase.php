<?php

namespace Tests;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * In a parallel run (`artisan test --parallel`) each process gets a test database of its own:
 * `testing_2` for process 2. Laravel's own setup would create them as the app's database user, which
 * can't create databases (phpunit.xml switches it off). Instead the owner creates each one and gives the
 * app user the same rights as in every other database (docker/pgsql/app-role.sql), so row-level
 * security still applies.
 */
final class ParallelDatabase
{
    private const string SETUP_CONNECTION = 'parallel_setup';

    /** The database this process has prepared, so it is prepared once per process, not per test. */
    private static ?string $prepared = null;

    public static function use(Application $app): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');

        if (! is_string($token) || $token === '') {
            return;
        }

        $config = $app->make('config');
        $default = $config->get('database.default');

        // A URL names its own database and would win over the one set below, so every process would use it.
        foreach ([$default, 'owner'] as $connection) {
            if (filled($config->get("database.connections.{$connection}.url"))) {
                throw new RuntimeException("Parallel tests need the database connection '{$connection}' without a URL (DB_URL / DB_OWNER_URL).");
            }
        }

        $base = $config->get("database.connections.{$default}.database");
        $database = "{$base}_{$token}";

        if (self::$prepared !== $database) {
            self::prepare($app, $base, $database);
            self::$prepared = $database;
        }

        $config->set("database.connections.{$default}.database", $database);
        $config->set('database.connections.owner.database', $database);

        // A service provider may already have connected to the shared database while the app started.
        $app->make(DatabaseManager::class)->purge($default);
        $app->make(DatabaseManager::class)->purge('owner');
    }

    /**
     * docker/pgsql/app-role.sql with its psql variables filled in, so the rights are written down once.
     */
    public static function appRights(string $script, string $database, string $appUser, string $owner): string
    {
        $quote = fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
        $sql = strtr(
            (string) preg_replace('/--.*$/m', '', $script),
            [':"DBNAME"' => $quote($database), ':"app_user"' => $quote($appUser), ':"owner"' => $quote($owner)],
        );

        if (preg_match('/:["\'][a-zA-Z_]|^\s*\\\\/m', $sql) === 1) {
            throw new RuntimeException('docker/pgsql/app-role.sql uses psql features Tests\ParallelDatabase does not fill in; teach it the new ones.');
        }

        return $sql;
    }

    /**
     * Creates the database if it is missing, and grants the app user's rights every time: they are safe
     * to repeat, and a database left over from an interrupted run or an older app-role.sql gets them too.
     */
    private static function prepare(Application $app, string $base, string $database): void
    {
        $config = $app->make('config');
        $db = $app->make(DatabaseManager::class);
        $config->set('database.connections.'.self::SETUP_CONNECTION, [...$config->get('database.connections.owner'), 'database' => $base]);

        try {
            $setup = $db->connection(self::SETUP_CONNECTION);

            if ($setup->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$database]) === null) {
                try {
                    $setup->statement('CREATE DATABASE '.$setup->getQueryGrammar()->wrap($database));
                } catch (QueryException $exception) {
                    // Another run created it a moment ago.
                    if ($exception->getCode() !== '42P04') {
                        throw $exception;
                    }
                }
            }

            $db->purge(self::SETUP_CONNECTION);
            $config->set('database.connections.'.self::SETUP_CONNECTION.'.database', $database);
            $db->connection(self::SETUP_CONNECTION)->unprepared(self::appRights(
                (string) file_get_contents(dirname(__DIR__).'/docker/pgsql/app-role.sql'),
                $database,
                $config->get('database.connections.'.$config->get('database.default').'.username'),
                $config->get('database.connections.owner.username'),
            ));
        } finally {
            $db->purge(self::SETUP_CONNECTION);
            $config->set('database.connections.'.self::SETUP_CONNECTION, null);
        }
    }
}
