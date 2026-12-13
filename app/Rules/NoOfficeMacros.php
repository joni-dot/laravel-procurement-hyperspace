<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use XMLReader;
use ZipArchive;

/**
 * Refuses Word and Excel files that hold macros, whatever their name: a .docm or .xlsm renamed to
 * .docx or .xlsx has the same content type as a real one, so the extension and type checks let it in.
 *
 * Such a file is a zip archive. It is refused when its list of content types names a macro part
 * (a macro-enabled main document, a VBA project or an Excel 4.0 macro sheet), or when it holds a VBA
 * project under the name Word and Excel give it, in any folder. The archive comes from anyone, so
 * only its table of contents and that one small list are read, never unpacked to disk, and an
 * archive that can't be read that way is refused too.
 */
class NoOfficeMacros implements ValidationRule
{
    private const array OFFICE_EXTENSIONS = ['docx', 'xlsx'];

    /** A real document has a few dozen parts; a workbook full of pictures a few hundred. */
    private const int MAX_PARTS = 5_000;

    /** The list of content types is a few kilobytes even in a workbook of a thousand sheets. */
    private const int MAX_CONTENT_TYPES_BYTES = 1024 * 1024;

    private const string CONTENT_TYPES = '[Content_Types].xml';

    /** Content types (lowercase) that mark macros: .docm/.xlsm/.dotm/.xltm/.xlam, VBA projects and their data, Excel 4.0 macro sheets. */
    private const array MACRO_CONTENT_TYPES = ['macroenabled', 'vbaproject', 'vbadata', 'macrosheet'];

    /** Part names (lowercase) Word and Excel give VBA code. */
    private const array MACRO_PART_NAMES = ['vbaproject.bin', 'vbadata.xml'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $this->isOfficeFile($value)) {
            return;
        }

        $refusal = $this->refusal((string) $value->getRealPath());

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    /**
     * By its name or by its content, so a Word file named .pdf is checked too.
     */
    private function isOfficeFile(UploadedFile $file): bool
    {
        return in_array(strtolower($file->getClientOriginalExtension()), self::OFFICE_EXTENSIONS, true)
            || in_array($file->guessExtension(), self::OFFICE_EXTENSIONS, true);
    }

    /**
     * Why the file is refused, or null when it has no macros.
     */
    private function refusal(string $path): ?string
    {
        $zip = new ZipArchive;

        if ($path === '' || $zip->open($path, ZipArchive::RDONLY) !== true) {
            return self::unreadable();
        }

        try {
            if ($zip->numFiles > self::MAX_PARTS) {
                return self::tooManyParts();
            }

            if ($this->holdsMacroPart($zip)) {
                return self::macros();
            }

            $contentTypes = $this->contentTypes($zip);

            if ($contentTypes === null) {
                return self::unreadable();
            }

            return $this->namesMacros($contentTypes) ? self::macros() : null;
        } finally {
            $zip->close();
        }
    }

    private static function macros(): string
    {
        return __('This file contains macros. Save it as a normal .docx or .xlsx file without macros and upload it again.');
    }

    /**
     * Such a file may open fine (a workbook full of pictures), so "damaged" would send the person looking for a fault.
     */
    private static function tooManyParts(): string
    {
        return __('This file has too many parts to check for macros. Save it with fewer pictures or split it into smaller files, then upload it again.');
    }

    private static function unreadable(): string
    {
        return __('This file is damaged or could not be opened. Check that it opens on your computer, then upload it again.');
    }

    private function holdsMacroPart(ZipArchive $zip): bool
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = strtolower((string) $zip->getNameIndex($index));

            if (in_array(basename(str_replace('\\', '/', $name)), self::MACRO_PART_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every content type the list names, or null when it is missing, too big or not XML. Read with
     * a size limit that holds whatever size the archive claims for it.
     *
     * @return list<string>|null
     */
    private function contentTypes(ZipArchive $zip): ?array
    {
        $index = $zip->locateName(self::CONTENT_TYPES, ZipArchive::FL_NOCASE);
        $xml = $index === false ? false : $zip->getFromIndex($index, self::MAX_CONTENT_TYPES_BYTES + 1);

        if ($xml === false || $xml === '' || strlen($xml) > self::MAX_CONTENT_TYPES_BYTES) {
            return null;
        }

        return $this->contentTypeAttributes($xml);
    }

    /**
     * Read with an XML parser, so any encoding or character reference reads as Word would read it.
     * A document type declaration is refused: no real list has one, and it could define entities.
     *
     * @return list<string>|null
     */
    private function contentTypeAttributes(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        $types = [];

        try {
            if (! $reader->XML($xml, null, LIBXML_NONET)) {
                return null;
            }

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return null;
                }

                if ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, ['Default', 'Override'], true)) {
                    $types[] = (string) $reader->getAttribute('ContentType');
                }
            }

            return libxml_get_errors() === [] ? $types : null;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @param  list<string>  $contentTypes
     */
    private function namesMacros(array $contentTypes): bool
    {
        foreach ($contentTypes as $type) {
            foreach (self::MACRO_CONTENT_TYPES as $marker) {
                if (str_contains(strtolower($type), $marker)) {
                    return true;
                }
            }
        }

        return false;
    }
}
