<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The shadcn-vue registry has shipped components that import `cn` from an unrelated npm
 * package called "cn", and its installer then added that package to the project. Our `cn`
 * is the helper in resources/js/lib/utils.ts; a stranger's package must never stand in for it.
 */
class UiComponentImportsTest extends TestCase
{
    public function test_no_frontend_file_imports_cn_from_a_package(): void
    {
        $offenders = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path('resources/js'), RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (! in_array($file->getExtension(), ['vue', 'ts'], true)) {
                continue;
            }

            // Static imports, dynamic imports and deep paths such as 'cn/dist/index.js'.
            if (preg_match('#(from|import\s*\()\s*[\'"]cn(/[^\'"]*)?[\'"]#', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Import cn from "@/lib/utils" instead.');
    }

    public function test_the_cn_package_is_not_installed(): void
    {
        $package = json_decode((string) file_get_contents($this->path('package.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach (['dependencies', 'devDependencies', 'optionalDependencies'] as $group) {
            $this->assertArrayNotHasKey('cn', $package[$group] ?? [], "Remove the \"cn\" package from {$group}.");
        }
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 2).'/'.$relative;
    }
}
