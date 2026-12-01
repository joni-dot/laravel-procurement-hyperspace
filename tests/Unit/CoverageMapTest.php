<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Impact\CoverageMap;

/**
 * The map is built from the working folder, uncommitted changes included. A file is tested again only
 * when it differs from what the map saw, so every run doesn't keep picking yesterday's edits.
 */
class CoverageMapTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/coverage-map-test-'.getmypid();
        mkdir($this->root);
        file_put_contents("{$this->root}/seen.php", 'edited before the build');
        file_put_contents("{$this->root}/edited-again.php", 'edited before the build');
        file_put_contents("{$this->root}/committed.php", 'changed in a commit after the build');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("{$this->root}/*") ?: []);
        rmdir($this->root);

        parent::tearDown();
    }

    public function test_only_changes_the_map_did_not_see_count(): void
    {
        $map = new CoverageMap([], 'abc123', [
            'seen.php' => CoverageMap::fingerprint("{$this->root}/seen.php"),
            'edited-again.php' => CoverageMap::fingerprint("{$this->root}/edited-again.php"),
            'deleted.php' => null,
            'restored.php' => null,
        ]);

        file_put_contents("{$this->root}/edited-again.php", 'edited after the build');
        file_put_contents("{$this->root}/restored.php", 'back again');

        $this->assertSame(
            ['committed.php', 'edited-again.php', 'restored.php'],
            $this->sorted($map->unvouched(['seen.php', 'edited-again.php', 'deleted.php', 'committed.php'], $this->root)),
        );
    }

    public function test_the_fingerprint_matches_the_sha1sum_command(): void
    {
        $this->assertSame(sha1('edited before the build'), CoverageMap::fingerprint("{$this->root}/seen.php"));
        $this->assertNull(CoverageMap::fingerprint("{$this->root}/missing.php"));
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function sorted(array $files): array
    {
        sort($files);

        return $files;
    }
}
