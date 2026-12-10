<?php

namespace Tests\Impact;

/**
 * The Inertia pages each browser test spec opened, as the browser tests wrote them down with PAGE_MAP_FILE
 * set (tests/Browser/support/test.ts): one JSON line per test, {"spec": ..., "pages": [...]}. A full run
 * writes one file; the three parts of a run on GitHub write one each, so the files are read together.
 */
final class PageMap
{
    /**
     * @param  list<string>  $files
     * @return array<string, list<string>> spec => the pages its tests opened
     */
    public static function load(array $files): array
    {
        $pages = [];

        foreach ($files as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $test = json_decode($line, true);

                if (! is_array($test) || ! is_string($test['spec'] ?? null) || ! is_array($test['pages'] ?? null)) {
                    continue;
                }

                $pages[$test['spec']] = [...$pages[$test['spec']] ?? [], ...array_filter($test['pages'], is_string(...))];
            }
        }

        foreach ($pages as $spec => $opened) {
            $opened = array_values(array_unique($opened));
            sort($opened);
            $pages[$spec] = $opened;
        }

        ksort($pages);

        return $pages;
    }
}
