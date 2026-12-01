<?php

namespace Tests\Unit;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Impact\SelectedTestsConfig;

/**
 * bin/test-changed runs the selected tests in parallel through a configuration of their own. It must run
 * exactly those files, with every other setting of phpunit.xml, from any folder.
 */
class SelectedTestsConfigTest extends TestCase
{
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->target = sys_get_temp_dir().'/selected-tests-config-test-'.getmypid().'.xml';
    }

    protected function tearDown(): void
    {
        @unlink($this->target);

        parent::tearDown();
    }

    public function test_it_lists_only_the_selected_files_with_absolute_paths()
    {
        $root = dirname(__DIR__, 2);

        SelectedTestsConfig::write($root, ['tests/Unit/ExampleTest.php', 'tests/Feature/HomeTest.php'], $this->target);

        $document = new DOMDocument;
        $this->assertTrue($document->load($this->target));
        $xpath = new DOMXPath($document);

        $this->assertSame(
            ["{$root}/tests/Unit/ExampleTest.php", "{$root}/tests/Feature/HomeTest.php"],
            array_map(fn ($node) => $node->nodeValue, iterator_to_array($xpath->query('/phpunit/testsuites/testsuite/file') ?: [])),
        );
        $this->assertSame(0, $xpath->query('//testsuite/directory')?->length);
        $this->assertSame("{$root}/tests/bootstrap.php", $document->documentElement?->getAttribute('bootstrap'));
        $this->assertSame("{$root}/app", $xpath->query('/phpunit/source/include/directory')?->item(0)?->nodeValue);
        $this->assertSame(
            (new DOMXPath($this->phpunitXml($root)))->query('/phpunit/php/*')?->length,
            $xpath->query('/phpunit/php/*')?->length,
            'Every environment setting is kept.',
        );
    }

    private function phpunitXml(string $root): DOMDocument
    {
        $document = new DOMDocument;
        $document->load("{$root}/phpunit.xml");

        return $document;
    }
}
