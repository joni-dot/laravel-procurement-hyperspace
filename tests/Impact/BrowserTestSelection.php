<?php

namespace Tests\Impact;

/**
 * Picks the browser tests that changed files can affect, for bin/browser-test --changed. A page map, written
 * down while the browser tests ran, says which Inertia pages each spec opens; the frontend imports say which
 * pages show a changed component; the PHP test map says which pages a changed PHP file serves. When unsure
 * it picks more. Every browser test still runs on GitHub before a merge.
 *
 * A changed text comes in as "lang/en.json#<text>" (bin/browser-test reads the changed keys from the diff),
 * so a new wording runs only the tests of the pages that show it.
 */
final class BrowserTestSelection
{
    /** Paths every page depends on, or that change how the browser tests run. */
    private const array EVERY_TEST = [
        'tests/Browser/support/*', 'tests/Browser/*.setup.ts', 'tests/Browser/*.sh', 'playwright.config.ts',
        'package.json', 'pnpm-lock.yaml', 'pnpm-workspace.yaml', '.npmrc', 'vite.config.ts', 'tsconfig.json', 'components.json',
        'composer.json', 'composer.lock', 'compose.yaml', 'docker/*', 'public/*', 'resources/css/*', 'resources/views/*',
        'bootstrap/*', 'config/*', 'routes/*', 'app/Modules/*/routes/*', 'app/Providers/*', 'app/Modules/*/*ServiceProvider.php',
        'app/Http/Middleware/*', 'app/Console/Commands/PrepareBrowserTests.php',
        'database/*', 'app/Modules/*/Database/*',
    ];

    /** Paths no browser test can notice. */
    private const array UNSEEN = [
        '*.md', 'LICENSE', '.editorconfig', '.gitattributes', '.gitignore', '.dockerignore', 'pint.json', 'phpstan.neon',
        'phpunit.xml', 'Dockerfile', 'compose.production.yaml', 'docs/*', '.github/*', '.claude/*', 'bin/*', 'storage/*',
        'tests/Feature/*', 'tests/Unit/*', 'tests/Impact/*', 'tests/Qa/*', 'tests/*.php', 'tests/Concerns/*',
        'resources/views/mail/*', 'resources/api/*',
    ];

    /** Page folders of a module whose pages aren't named after it: the connector module shows its work on both. */
    private const array MODULE_PAGES = ['Sourcing' => ['srm/', 'ppr/']];

    /** @var array<string, true> */
    private array $pageNames;

    /** Whether a change reached a page, so a spec the page map doesn't know might open it. */
    private bool $reachedPages = false;

    /**
     * @param  array<string, list<string>>  $pagesBySpec  spec => the pages it opened when the page map was written
     * @param  array<string, string>  $specs  every spec file there is now => its source
     * @param  array<string, string>  $frontend  every file under resources/js => its source
     * @param  array<string, string>  $code  every PHP file under app/ => its source
     * @param  array<string, list<string>>|null  $phpMap  PHP code file => the PHP tests that ran it; null without a map
     * @param  array<string, string>  $phpTests  PHP test file => its source
     */
    public function __construct(
        private readonly array $pagesBySpec,
        private readonly array $specs,
        private readonly FrontendImports $imports,
        private readonly array $frontend,
        private readonly array $code,
        private readonly ?array $phpMap,
        private readonly array $phpTests,
    ) {
        $this->pageNames = array_fill_keys($imports->pageNames(), true);
    }

    /**
     * @param  list<string>  $changed  changed paths, and "lang/<locale>.json#<text>" for each changed text
     */
    public function select(array $changed): Selection
    {
        $selection = new Selection;
        $this->reachedPages = false;

        foreach (array_unique($changed) as $path) {
            $this->pick($path, $selection);
        }

        // A spec the page map doesn't know yet can't be ruled out.
        $unmapped = array_values(array_diff(array_keys($this->specs), array_keys(array_filter($this->pagesBySpec))));

        if ($this->reachedPages && ! $selection->everything && $unmapped !== []) {
            $selection->add('(page map)', $unmapped, 'specs the page map knows no pages of');
        }

        return $selection;
    }

    private function pick(string $path, Selection $selection): void
    {
        match (true) {
            preg_match('#^(lang/[\w-]+\.json)\#(.+)$#s', $path, $text) === 1 => $this->pickText($text[1], $this->decoded($text[2]), $selection),
            preg_match('#^lang/[\w-]+\.json$#', $path) === 1 => $selection->add($path, [], 'its changed texts pick the tests'),
            str_ends_with($path, '.spec.ts') && str_starts_with($path, 'tests/Browser/') => isset($this->specs[$path])
                ? $selection->add($path, [$path], 'changed spec')
                : $selection->add($path, [], 'removed spec'),
            $this->matches($path, self::UNSEEN) => $selection->add($path, [], 'no browser test notices it'),
            $this->matches($path, self::EVERY_TEST) => $selection->addEverything($path, 'every page depends on it or on how it runs the tests'),
            str_starts_with($path, 'resources/js/') => $this->pickFrontend($path, $selection),
            preg_match('#^app/.+\.php$#', $path) === 1 => $this->pickCode($path, $selection),
            default => $selection->addEverything($path, 'nothing narrower is known for this path'),
        };
    }

    private function pickFrontend(string $file, Selection $selection): void
    {
        $pages = $this->imports->pagesShowing($file);

        if ($pages === null) {
            $selection->addEverything($file, 'app.ts shows it on every page');

            return;
        }

        $this->addPages($file, $pages, $selection, 'the pages that show it');
    }

    private function pickCode(string $file, Selection $selection): void
    {
        if ($this->phpMap === null) {
            $selection->addEverything($file, 'without a PHP test map, no page can be ruled out (bin/test-changed builds one)');

            return;
        }

        $pages = $this->pagesNamedIn($this->code[$file] ?? '');

        foreach ($this->phpMap[$file] ?? [] as $test) {
            $pages = [...$pages, ...$this->pagesNamedIn($this->phpTests[$test] ?? '')];
        }

        if ($pages !== []) {
            $this->addPages($file, $pages, $selection, 'the pages it names and the pages of the PHP tests that ran it');

            return;
        }

        // Code behind a form or a redirect names no page, and neither do the PHP tests that check the redirect.
        $modulePages = $this->modulePages($file);

        $modulePages === []
            ? $selection->addEverything($file, 'it names no page, and it is not in a module with pages of its own')
            : $this->addPages($file, $modulePages, $selection, 'it names no page: the pages of its module');
    }

    /**
     * @return list<string>
     */
    private function modulePages(string $file): array
    {
        if (preg_match('#^app/Modules/(\w+)/#', $file, $module) !== 1) {
            return [];
        }

        $folders = self::MODULE_PAGES[$module[1]] ?? [strtolower($module[1]).'/'];

        return array_values(array_filter(
            array_keys($this->pageNames),
            fn (string $page): bool => array_any($folders, fn (string $folder): bool => str_starts_with($page, $folder)),
        ));
    }

    private function pickText(string $languageFile, string $text, Selection $selection): void
    {
        $quoted = '/[\'"]'.preg_quote($text, '/').'[\'"]/';
        $pages = [];

        foreach ($this->frontend as $file => $source) {
            if (preg_match($quoted, $source) === 1) {
                $pages = [...$pages, ...($this->imports->pagesShowing($file) ?? $this->everyPage())];
            }
        }

        foreach ($this->code as $file => $source) {
            if (preg_match($quoted, $source) === 1) {
                $pages = [...$pages, ...$this->pagesNamedIn($source)];

                foreach ($this->phpMap[$file] ?? [] as $test) {
                    $pages = [...$pages, ...$this->pagesNamedIn($this->phpTests[$test] ?? '')];
                }

                if ($this->pagesNamedIn($source) === [] && ! isset($this->phpMap[$file])) {
                    $pages = [...$pages, ...($this->modulePages($file) ?: $this->everyPage())];
                }
            }
        }

        $this->addPages("{$languageFile} \"{$text}\"", $pages, $selection, 'the pages that show this text');

        // A text shown after a redirect may come from code that names no page; the specs that check it still know it.
        $checking = array_keys(array_filter($this->specs, fn (string $source): bool => str_contains($source, $text)));
        $selection->add("{$languageFile} \"{$text}\"", $checking, count($checking).' specs that check this text');
    }

    /**
     * @param  list<string>  $pages
     */
    private function addPages(string $path, array $pages, Selection $selection, string $why): void
    {
        $pages = array_values(array_unique($pages));
        $this->reachedPages = $this->reachedPages || $pages !== [];
        $specs = array_keys(array_filter(
            $this->pagesBySpec,
            fn (array $opened, string $spec): bool => isset($this->specs[$spec]) && array_intersect($opened, $pages) !== [],
            ARRAY_FILTER_USE_BOTH,
        ));

        $selection->add($path, $specs, $pages === [] ? 'no page shows it' : $why.' ('.count($pages).' pages)');
    }

    /**
     * The page names quoted in this source, as Inertia::render() and assertInertia() name them.
     *
     * @return list<string>
     */
    private function pagesNamedIn(string $source): array
    {
        preg_match_all('#[\'"]([\w/-]+)[\'"]#', $source, $strings);

        return array_values(array_unique(array_filter($strings[1], fn (string $string): bool => isset($this->pageNames[$string]))));
    }

    /** The key comes as it is written in the JSON file, escapes and all. */
    private function decoded(string $key): string
    {
        $decoded = json_decode('"'.$key.'"');

        return is_string($decoded) ? $decoded : $key;
    }

    /**
     * @return list<string>
     */
    private function everyPage(): array
    {
        return array_keys($this->pageNames);
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matches(string $path, array $patterns): bool
    {
        return array_any($patterns, fn (string $pattern): bool => fnmatch($pattern, $path));
    }
}
