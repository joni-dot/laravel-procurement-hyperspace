<?php

/*
 * Run by bin/test-changed inside the app container. Paths come in on standard input, one per line.
 *
 *   php tests/Impact/impact.php build <coverage file> <map file> <commit>   (input: sha1sum lines of the files
 *                                                                           with uncommitted changes, "-" if deleted)
 *   php tests/Impact/impact.php select <map file>                           (input: changed files)
 *   php tests/Impact/impact.php config <target file>                        (input: the selected test files)
 *
 * select prints "none", "everything" or "some" on the first line, then the test files; why each path
 * picked what it did goes to standard error.
 */

use Tests\Impact\CoverageMap;
use Tests\Impact\SelectedTestsConfig;
use Tests\Impact\TestSelection;

require __DIR__.'/../../vendor/autoload.php';

$root = dirname(__DIR__, 2);
$input = array_values(array_filter(array_map(trim(...), file('php://stdin') ?: []), fn (string $line): bool => $line !== ''));

switch ($argv[1] ?? '') {
    case 'build':
        [, , $coverageFile, $mapFile, $commit] = $argv;
        $uncommitted = [];

        foreach ($input as $line) {
            [$fingerprint, $file] = preg_split('/\s+/', $line, 2) ?: ['-', ''];
            $uncommitted[$file] = $fingerprint === '-' ? null : $fingerprint;
        }

        $map = CoverageMap::fromCoverage($coverageFile, $root, $commit, $uncommitted);
        $map->save($mapFile);
        fwrite(STDERR, 'The map links '.count($map->files)." code files to the tests that ran them.\n");
        break;

    case 'select':
        $map = CoverageMap::load($argv[2]);
        $selection = new TestSelection(
            $map->files,
            CoverageMap::sources($root, ['tests/Feature', 'tests/Unit'], 'Test.php'),
            CoverageMap::sources($root, ['app', 'database/factories', 'database/migrations', 'database/seeders']),
        )->select($map->unvouched($input, $root));

        fwrite(STDERR, implode("\n", $selection->reasons())."\n");
        echo match (true) {
            $selection->everything => "everything\n",
            $selection->isEmpty() => "none\n",
            default => "some\n".implode("\n", $selection->tests())."\n",
        };
        break;

    case 'config':
        SelectedTestsConfig::write($root, $input, $argv[2]);
        break;

    default:
        fwrite(STDERR, "Usage: php tests/Impact/impact.php build|select|config ...\n");
        exit(2);
}
