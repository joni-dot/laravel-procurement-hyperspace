<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Number fields are text fields with an `inputmode`, so the server gets exactly what was typed. A browser's
 * number field changes a decimal comma on its own: Chromium dropped it ("12,5" saved as 125) and Firefox
 * emptied the field; `v-model.number` reads "2,5" as 2. The server accepts a decimal comma where decimals
 * are allowed (App\Http\DecimalText) and refuses it where only whole numbers are.
 */
class NumberInputsTest extends TestCase
{
    public function test_no_page_uses_a_browser_number_field_or_reads_typed_numbers_itself(): void
    {
        $offenders = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/js', RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'vue') {
                continue;
            }

            if (preg_match('/type="number"|v-model\.number/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Use type="text" with inputmode="decimal" or "numeric" (none for negative numbers), and v-model without .number.');
    }
}
