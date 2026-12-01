<?php

namespace Tests\Impact;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * phpunit.xml with its test suites replaced by the selected test files. A parallel run (paratest) takes
 * only one test path, so running chosen files in parallel needs a configuration of its own. Its paths
 * are made absolute, because PHPUnit reads them relative to the folder the configuration is in.
 */
final class SelectedTestsConfig
{
    private const string SCHEMA_INSTANCE = 'http://www.w3.org/2001/XMLSchema-instance';

    /**
     * @param  list<string>  $tests  test files, relative to the project folder
     */
    public static function write(string $root, array $tests, string $target): void
    {
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;

        if (! $document->load("{$root}/phpunit.xml")) {
            throw new RuntimeException("Can't read {$root}/phpunit.xml");
        }

        $phpunit = $document->documentElement;

        if (! $phpunit instanceof DOMElement) {
            throw new RuntimeException('phpunit.xml has no <phpunit> element.');
        }

        $phpunit->setAttribute('bootstrap', "{$root}/{$phpunit->getAttribute('bootstrap')}");
        $phpunit->setAttributeNS(self::SCHEMA_INSTANCE, 'xsi:noNamespaceSchemaLocation', "{$root}/{$phpunit->getAttributeNS(self::SCHEMA_INSTANCE, 'noNamespaceSchemaLocation')}");

        $suites = $document->getElementsByTagName('testsuites')->item(0);
        $selected = $document->createElement('testsuites');
        $suite = $selected->appendChild($document->createElement('testsuite'));
        $suite->setAttribute('name', 'Selected');

        foreach ($tests as $test) {
            $suite->appendChild($document->createElement('file'))->appendChild($document->createTextNode("{$root}/{$test}"));
        }

        if ($suites === null) {
            $phpunit->appendChild($selected);
        } else {
            $phpunit->replaceChild($selected, $suites);
        }

        // What's left are the code folders that coverage reports on.
        foreach ($document->getElementsByTagName('directory') as $directory) {
            $directory->nodeValue = "{$root}/{$directory->nodeValue}";
        }

        $temporary = "{$target}.".getmypid();

        if ($document->save($temporary) === false || ! rename($temporary, $target)) {
            throw new RuntimeException("Can't write {$target}");
        }
    }
}
