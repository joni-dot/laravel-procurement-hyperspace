<?php

namespace Tests\Impact;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SebastianBergmann\CodeCoverage\CodeCoverage;

/**
 * Which test files ran each code file, read from one full test run with coverage (--coverage-php).
 * It is kept in a git-ignored file, together with the commit it was built at and a fingerprint of each
 * file that had uncommitted changes then: changes made after the build are the ones it can't vouch for.
 */
final class CoverageMap
{
    /**
     * @param  array<string, list<string>>  $files  code file => test files
     * @param  array<string, string|null>  $uncommitted  file => its content hash at the build, null if it was deleted
     */
    public function __construct(public readonly array $files, public readonly string $commit, public readonly array $uncommitted) {}

    /**
     * @param  array<string, string|null>  $uncommitted  files with uncommitted changes, fingerprinted before the tests ran
     */
    public static function fromCoverage(string $coverageFile, string $root, string $commit, array $uncommitted): self
    {
        $coverage = include $coverageFile;

        if (! $coverage instanceof CodeCoverage) {
            throw new RuntimeException("Not a PHPUnit coverage file: {$coverageFile}");
        }

        $files = [];

        foreach ($coverage->getData()->lineCoverage() as $path => $lines) {
            $tests = [];

            foreach ($lines as $testIds) {
                foreach ($testIds ?? [] as $testId) {
                    $tests[self::testFile($testId)] = true;
                }
            }

            if ($tests !== []) {
                $tests = array_keys($tests);
                sort($tests);
                $files[self::relative($path, $root)] = $tests;
            }
        }

        ksort($files);

        return new self($files, $commit, $uncommitted);
    }

    public static function load(string $mapFile): self
    {
        /** @var array{files: array<string, list<string>>, commit: string, uncommitted: array<string, string|null>} $data */
        $data = json_decode((string) file_get_contents($mapFile), true, flags: JSON_THROW_ON_ERROR);

        return new self($data['files'], $data['commit'], $data['uncommitted']);
    }

    /**
     * The changed files the map can't vouch for: files changed since the commit it was built at, except an
     * uncommitted change it already saw, and files changed again after it was built.
     *
     * @param  list<string>  $changedSinceCommit
     * @return list<string>
     */
    public function unvouched(array $changedSinceCommit, string $root): array
    {
        $unvouched = [];

        foreach ([...$changedSinceCommit, ...array_keys($this->uncommitted)] as $file) {
            if (! array_key_exists($file, $this->uncommitted) || self::fingerprint("{$root}/{$file}") !== $this->uncommitted[$file]) {
                $unvouched[$file] = true;
            }
        }

        return array_keys($unvouched);
    }

    /** The same value as the sha1sum command gives, so the host can take it before the tests run. */
    public static function fingerprint(string $path): ?string
    {
        return is_file($path) ? (sha1_file($path) ?: null) : null;
    }

    /** Writes through a temporary file, so a run reading the map never sees half of it. */
    public function save(string $mapFile): void
    {
        $json = json_encode(['commit' => $this->commit, 'uncommitted' => $this->uncommitted, 'files' => $this->files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $temporary = "{$mapFile}.".getmypid();

        if (! is_dir(dirname($mapFile))) {
            mkdir(dirname($mapFile), recursive: true);
        }

        file_put_contents($temporary, $json);
        rename($temporary, $mapFile);
    }

    /**
     * Every PHP file under the given folders, with its source, keyed by its path in the project.
     *
     * @param  list<string>  $folders
     * @return array<string, string>
     */
    public static function sources(string $root, array $folders, string $suffix = '.php'): array
    {
        $sources = [];

        foreach ($folders as $folder) {
            if (! is_dir("{$root}/{$folder}")) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$folder}", RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                $path = self::relative($file->getPathname(), $root);

                if (str_ends_with($path, $suffix)) {
                    $sources[$path] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        ksort($sources);

        return $sources;
    }

    /** "Tests\Feature\HomeTest::test_x with data set #1" becomes tests/Feature/HomeTest.php. */
    private static function testFile(string $testId): string
    {
        $class = explode('::', $testId, 2)[0];

        return 'tests/'.str_replace('\\', '/', substr($class, strlen('Tests\\'))).'.php';
    }

    private static function relative(string $path, string $root): string
    {
        return ltrim(substr($path, strlen(rtrim($root, '/'))), '/');
    }
}
