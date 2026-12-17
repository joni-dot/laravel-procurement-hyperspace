<?php

namespace App\Database;

use RuntimeException;

/**
 * Lets one migration stand in for the older ones it was squashed from. A database those built (a
 * development copy, or an installation of an earlier version) already has every table, so the new
 * migration only records itself. A database that ran some of them but not all can't be brought up to
 * date from here: it first needs the last version that still has the old files.
 */
final class SquashedMigrations
{
    /** The last commit with the separate migrations that the squashed ones replace. */
    public const string LAST_COMMIT_WITH_OLD_MIGRATIONS = 'e786eb2f06817e59010f8c20d7c116dbf5c6640e';

    /**
     * Whether this database already ran every migration in $replaced.
     *
     * @param  list<string>  $replaced  the old migrations' names, as the migrations table records them
     */
    public static function alreadyRan(array $replaced): bool
    {
        $ran = array_intersect($replaced, app('migrator')->getRepository()->getRan());

        if ($ran === []) {
            return false;
        }

        if (count($ran) === count($replaced)) {
            return true;
        }

        throw new RuntimeException(sprintf(
            'This database ran only some of the older migrations. Update to commit %s first and run its migrations, then update to this version.',
            self::LAST_COMMIT_WITH_OLD_MIGRATIONS,
        ));
    }
}
