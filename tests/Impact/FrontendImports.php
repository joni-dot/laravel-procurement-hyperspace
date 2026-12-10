<?php

namespace Tests\Impact;

/**
 * Which frontend files import which, read from their import lines, so a changed component leads to the
 * Inertia pages that show it. app.ts and the layouts it imports are on every page.
 */
final class FrontendImports
{
    public const string ENTRY = 'resources/js/app.ts';

    private const string PAGES = 'resources/js/pages/';

    private const array EXTENSIONS = ['', '.ts', '.vue', '.js', '/index.ts', '/index.vue', '/index.js'];

    /** @var array<string, list<string>> file => the files that import it */
    private array $importers = [];

    /**
     * @param  array<string, string>  $sources  every frontend file under resources/js => its source
     */
    public function __construct(private readonly array $sources)
    {
        foreach (array_keys($sources) as $file) {
            foreach ($this->imports($file) as $imported) {
                $this->importers[$imported][] = $file;
            }
        }
    }

    public static function pageName(string $file): ?string
    {
        return str_starts_with($file, self::PAGES) && str_ends_with($file, '.vue')
            ? substr($file, strlen(self::PAGES), -strlen('.vue'))
            : null;
    }

    /**
     * @return list<string>
     */
    public function pageNames(): array
    {
        return array_values(array_filter(array_map(self::pageName(...), array_keys($this->sources))));
    }

    /**
     * The pages that show this file, itself or through the files that import it. Null when it is on every
     * page, because app.ts imports it.
     *
     * @return list<string>|null
     */
    public function pagesShowing(string $file): ?array
    {
        $seen = [$file => true];
        $waiting = [$file];
        $pages = [];

        while ($waiting !== []) {
            $current = array_pop($waiting);

            if ($current === self::ENTRY) {
                return null;
            }

            if (($page = self::pageName($current)) !== null) {
                $pages[] = $page;
            }

            foreach ($this->importers[$current] ?? [] as $importer) {
                if (! isset($seen[$importer])) {
                    $seen[$importer] = true;
                    $waiting[] = $importer;
                }
            }
        }

        sort($pages);

        return $pages;
    }

    /**
     * The project files this file imports: static and dynamic imports, re-exports and import.meta.glob().
     *
     * @return list<string>
     */
    public function imports(string $file): array
    {
        $source = $this->sources[$file] ?? '';
        preg_match_all('/(?:\bfrom|\bimport|\bimport\s*\(|\bimport\.meta\.glob(?:<[^>]*>)?\s*\()\s*[\'"]([^\'"]+)[\'"]/', $source, $matches);

        $imported = [];

        foreach ($matches[1] as $specifier) {
            $path = $this->pathOf($specifier, $file);

            if ($path === null) {
                continue;
            }

            foreach (str_contains($path, '*') ? $this->matching($path) : [$this->existing($path)] as $found) {
                if ($found !== null && $found !== $file) {
                    $imported[$found] = true;
                }
            }
        }

        return array_keys($imported);
    }

    /** The path in the project a specifier points to, without its extension; null for a package. */
    private function pathOf(string $specifier, string $from): ?string
    {
        $path = match (true) {
            str_starts_with($specifier, '@/') => 'resources/js/'.substr($specifier, 2),
            str_starts_with($specifier, './'), str_starts_with($specifier, '../') => dirname($from).'/'.$specifier,
            default => null,
        };

        return $path === null ? null : $this->normalised($path);
    }

    private function existing(string $path): ?string
    {
        foreach (self::EXTENSIONS as $extension) {
            if (isset($this->sources[$path.$extension])) {
                return $path.$extension;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function matching(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->sources), fn (string $file): bool => fnmatch($pattern, $file)));
    }

    private function normalised(string $path): string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            match ($part) {
                '', '.' => null,
                '..' => array_pop($parts),
                default => $parts[] = $part,
            };
        }

        return implode('/', $parts);
    }
}
