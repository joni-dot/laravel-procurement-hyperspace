<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ParallelDatabase;

/**
 * Parallel test databases get the app user's rights from docker/pgsql/app-role.sql, a psql script that
 * Tests\ParallelDatabase fills in itself. Anything it can't fill in must stop the run, not reach Postgres.
 */
class ParallelDatabaseTest extends TestCase
{
    public function test_the_real_rights_script_is_filled_in_completely()
    {
        $sql = ParallelDatabase::appRights(
            (string) file_get_contents(dirname(__DIR__, 2).'/docker/pgsql/app-role.sql'),
            'testing_3',
            'hyperspace_app',
            'hyperspace',
        );

        $this->assertStringContainsString('GRANT CONNECT ON DATABASE "testing_3" TO "hyperspace_app";', $sql);
        $this->assertStringContainsString('FOR ROLE "hyperspace" IN SCHEMA public', $sql);
        $this->assertStringNotContainsString(':"', $sql);
        $this->assertStringNotContainsString('--', $sql);
    }

    public function test_names_are_quoted_and_comments_after_a_statement_are_dropped()
    {
        $this->assertSame(
            'GRANT USAGE ON SCHEMA public TO "odd""name"; ',
            ParallelDatabase::appRights('GRANT USAGE ON SCHEMA public TO :"app_user"; -- why', 'd', 'odd"name', 'o'),
        );
    }

    public function test_psql_features_it_cannot_fill_in_stop_the_run()
    {
        foreach ([':"schema"', ":'app_password'", '\\connect other'] as $unknown) {
            try {
                ParallelDatabase::appRights("GRANT USAGE ON SCHEMA public TO :\"app_user\";\n{$unknown}", 'd', 'a', 'o');
                $this->fail("Not stopped: {$unknown}");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('app-role.sql', $exception->getMessage());
            }
        }
    }
}
