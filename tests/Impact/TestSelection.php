<?php

namespace Tests\Impact;

/**
 * Picks the PHP tests that changed files can affect, for quick feedback while building
 * (bin/test-changed). It uses a coverage map, which records the tests that ran each code file,
 * and rules for the files no map can know about. When unsure it picks more tests, not fewer. A test it
 * misses still runs in the full suite before every merge.
 */
final class TestSelection
{
    /**
     * Tests that read source files instead of running them, so no coverage map links them to a change.
     * They run whenever anything other than docs changes.
     */
    public const array SOURCE_READERS = [
        'tests/Feature/Platform/CompanySlugTest.php',
        'tests/Feature/TranslationsTest.php',
        'tests/Unit/DemoDataSourceTest.php',
        'tests/Unit/ModuleBoundariesTest.php',
        'tests/Unit/NumberInputsTest.php',
        'tests/Unit/Srm/CertificateReminderDefaultsTest.php',
        'tests/Unit/UiComponentImportsTest.php',
    ];

    /** The tests of this selection itself. */
    public const array OWN_TESTS = ['tests/Unit/BrowserTestSelectionTest.php', 'tests/Unit/CoverageMapTest.php', 'tests/Unit/SelectedTestsConfigTest.php', 'tests/Unit/TestSelectionTest.php'];

    /**
     * Files outside the code that one PHP test runs or reads, with that test. The API description is read
     * only by its test; the code it describes is in the map, which links that test to it.
     */
    public const array FILE_TESTS = [
        '.github/docs-only.sh' => 'tests/Unit/DocsOnlyChangeTest.php',
        'resources/api/openapi.yaml' => 'tests/Feature/Api/ApiDescriptionTest.php',
    ];

    /** Paths whose changes no PHP test can notice. */
    private const array UNSEEN_BY_TESTS = [
        '*.md', 'LICENSE', '.editorconfig', '.gitattributes', '.gitignore', '.dockerignore',
        'pint.json', 'phpstan.neon', 'playwright.config.ts',
        'docs/*', '.github/*', '.claude/*', 'bin/*', 'storage/*', 'tests/Browser/*', 'tests/Qa/*',
    ];

    /**
     * Paths only the source readers check; the browser tests cover the rest. The English texts in
     * lang/en.json are their own keys, so new wording changes the code that shows it, and that code's tests run.
     */
    private const array FRONTEND = [
        'resources/js/*', 'resources/css/*', 'lang/*.json', 'public/*',
        'package.json', 'pnpm-lock.yaml', 'pnpm-workspace.yaml', '.npmrc', 'tsconfig.json', 'vite.config.ts', 'components.json',
    ];

    /** @var array<string, string> class name => code file */
    private array $classFiles = [];

    /** @var array<string, true>|null */
    private ?array $migrationCode = null;

    /**
     * @param  array<string, list<string>>  $map  code file => the test files that ran it
     * @param  array<string, string>  $tests  every test file => its source
     * @param  array<string, string>  $code  every code file under app/ and database/ (migrations included) => its source
     */
    public function __construct(private readonly array $map, private readonly array $tests, private readonly array $code)
    {
        foreach (array_keys($code) as $file) {
            $this->classFiles[$this->className($file)] = $file;
        }
    }

    /**
     * @param  list<string>  $changed  changed paths, relative to the project folder
     */
    public function select(array $changed): Selection
    {
        $selection = new Selection;
        $sourceChanged = false;

        foreach (array_unique($changed) as $path) {
            if (isset(self::FILE_TESTS[$path])) {
                $selection->add($path, $this->existing([self::FILE_TESTS[$path]]), 'the test that runs or reads this file');

                continue;
            }

            if ($this->matches($path, self::UNSEEN_BY_TESTS)) {
                $selection->add($path, [], 'no PHP test reads it');

                continue;
            }

            $sourceChanged = true;
            $this->pick($path, $selection);
        }

        if ($sourceChanged) {
            $selection->add('(any source)', $this->existing(self::SOURCE_READERS), 'the tests that read source files');
        }

        return $selection;
    }

    private function pick(string $path, Selection $selection): void
    {
        match (true) {
            $this->isTest($path) => isset($this->tests[$path])
                ? $selection->add($path, [$path], 'changed test')
                : $selection->add($path, [], 'removed test'),
            str_starts_with($path, 'tests/Impact/') => $selection->add($path, self::OWN_TESTS, 'the test selection itself'),
            $this->matches($path, self::FRONTEND) => $this->pickFrontend($path, $selection),
            $this->isMigration($path) => $selection->addEverything($path, 'migrations run once per test run, so the map cannot tell which tests need them'),
            $this->isCode($path) => $this->pickCode($path, $selection),
            $this->isView($path) => $this->pickView($path, $selection),
            default => $selection->addEverything($path, 'nothing narrower is known for this path'),
        };
    }

    private function pickCode(string $file, Selection $selection): void
    {
        // The migrations run once per test run, so the map links the code they use to whichever test came first.
        if (isset($this->codeMigrationsUse()[$file])) {
            $selection->addEverything($file, 'the migrations use it, and the map cannot tell which tests need them');

            return;
        }

        if (isset($this->map[$file])) {
            $tests = $this->existing($this->map[$file]);
            $selection->add($file, $tests, count($tests).' test files ran it when the map was built');

            return;
        }

        // A new file, or one without a line a test could run (an enum of cases, an interface): the tests that
        // name it, and the tests of the code it uses and of the code that uses it.
        $tests = $this->testsNaming($this->className($file));

        foreach ([...$this->dependencies($file), ...$this->users($file)] as $related) {
            $tests = [...$tests, ...$this->existing($this->map[$related] ?? [])];
        }

        if (preg_match('#^app/Modules/(\w+)/#', $file, $module) === 1) {
            $tests = [...$tests, ...$this->testsUnder(["tests/Feature/{$module[1]}/", "tests/Unit/{$module[1]}/"])];
        }

        if ($tests === []) {
            $selection->addEverything($file, 'it is not in the map and no test or mapped code is linked to it');

            return;
        }

        $selection->add($file, $tests, 'not in the map: tests that name it, its module\'s tests, and the tests of the code it uses and that uses it');
    }

    /**
     * The code the migrations use, directly or through other code.
     *
     * @return array<string, true>
     */
    private function codeMigrationsUse(): array
    {
        if ($this->migrationCode !== null) {
            return $this->migrationCode;
        }

        $used = [];
        $waiting = array_values(array_filter(array_keys($this->code), $this->isMigration(...)));

        while ($waiting !== []) {
            foreach ($this->dependencies(array_pop($waiting)) as $dependency) {
                if (! isset($used[$dependency])) {
                    $used[$dependency] = true;
                    $waiting[] = $dependency;
                }
            }
        }

        return $this->migrationCode = $used;
    }

    /**
     * The code files that use this one: by its full class name, or by its short name in the same namespace.
     *
     * @return list<string>
     */
    private function users(string $file): array
    {
        $class = $this->className($file);
        $fullName = '/(?<![\w\\\\])\\\\?'.preg_quote($class, '/').'(?!\w)/';
        $shortName = '/\b'.preg_quote(basename($file, '.php'), '/').'\b/';

        return array_keys(array_filter(
            $this->code,
            fn (string $source, string $user): bool => $user !== $file
                && (preg_match($fullName, $source) === 1 || (dirname($user) === dirname($file) && preg_match($shortName, $source) === 1)),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    private function pickView(string $path, Selection $selection): void
    {
        $name = str_replace('/', '.', substr($path, strlen('resources/views/'), -strlen('.blade.php')));
        $users = array_keys(array_filter($this->code, fn (string $source): bool => str_contains($source, "'{$name}'") || str_contains($source, "\"{$name}\"")));

        if ($users === []) {
            $selection->addEverything($path, 'no code file names this view');

            return;
        }

        $tests = $this->testsNaming($name, quoted: true);

        foreach ($users as $user) {
            $tests = [...$tests, ...$this->existing($this->map[$user] ?? [])];
        }

        $selection->add($path, $tests, 'the tests of the code that shows this view');
    }

    private function pickFrontend(string $path, Selection $selection): void
    {
        // Inertia checks in tests that a page named by assertInertia() exists, so a renamed page can break them.
        if (preg_match('#^resources/js/pages/(.+)\.vue$#', $path, $page) === 1) {
            $selection->add($path, $this->testsNaming($page[1], quoted: true), 'frontend page: the tests that name it');

            return;
        }

        $selection->add($path, [], 'frontend: only the source readers check it here');
    }

    /**
     * @return list<string>
     */
    private function testsNaming(string $name, bool $quoted = false): array
    {
        $pattern = $quoted
            ? '/[\'"]'.preg_quote($name, '/').'[\'"]/'
            : '/(?<![\w\\\\])\\\\?'.preg_quote($name, '/').'(?!\w)/';

        $naming = [];

        foreach ($this->tests as $test => $source) {
            // A class named inside a string literal has its backslashes doubled.
            if (preg_match($pattern, str_replace('\\\\', '\\', $source)) === 1) {
                $naming[] = $test;
            }
        }

        return $naming;
    }

    /**
     * The code files this file uses: its imports, and classes of its own namespace named without one.
     *
     * @return list<string>
     */
    private function dependencies(string $file): array
    {
        $source = $this->code[$file] ?? '';
        $dependencies = [];

        preg_match_all('/^use\s+((?:App|Database)\\\\[\w\\\\]+)/m', $source, $imports);

        foreach ($imports[1] as $class) {
            if (isset($this->classFiles[$class])) {
                $dependencies[] = $this->classFiles[$class];
            }
        }

        foreach (array_keys($this->code) as $neighbour) {
            if ($neighbour !== $file && dirname($neighbour) === dirname($file)
                && preg_match('/\b'.preg_quote(basename($neighbour, '.php'), '/').'\b/', $source) === 1) {
                $dependencies[] = $neighbour;
            }
        }

        return $dependencies;
    }

    /**
     * @param  list<string>  $folders
     * @return list<string>
     */
    private function testsUnder(array $folders): array
    {
        return array_values(array_filter(
            array_keys($this->tests),
            fn (string $test): bool => array_any($folders, fn (string $folder): bool => str_starts_with($test, $folder)),
        ));
    }

    /**
     * Leaves out tests deleted since the map was built.
     *
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function existing(array $tests): array
    {
        return array_values(array_filter($tests, fn (string $test): bool => isset($this->tests[$test])));
    }

    private function className(string $file): string
    {
        return implode('\\', array_map(ucfirst(...), explode('/', substr($file, 0, -strlen('.php')))));
    }

    private function isTest(string $path): bool
    {
        return preg_match('#^tests/(Feature|Unit)/.+Test\.php$#', $path) === 1;
    }

    private function isMigration(string $path): bool
    {
        return preg_match('#^(database/migrations|app/Modules/\w+/Database/Migrations)/#', $path) === 1;
    }

    private function isCode(string $path): bool
    {
        return preg_match('#^(app|database/factories|database/seeders)/.+\.php$#', $path) === 1;
    }

    private function isView(string $path): bool
    {
        return preg_match('#^resources/views/.+\.blade\.php$#', $path) === 1;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matches(string $path, array $patterns): bool
    {
        return array_any($patterns, fn (string $pattern): bool => fnmatch($pattern, $path));
    }
}
