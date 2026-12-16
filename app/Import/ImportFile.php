<?php
declare(strict_types=1);

namespace App\Import;

use ZipArchive;

/**
 * Works out which product an export came from, by looking at it.
 *
 * Not by its name: a phone renames downloads, and nobody should have to know
 * that the one product writes CSV and the other JSON in a ZIP.
 */
final class ImportFile
{
    /** Unpacked. Ten times the largest export seen, and far from a bomb. */
    private const MAX_JSON_BYTES = 80 * 1024 * 1024;

    /** @throws UnreadableExport */
    public static function open(string $path, string $csvEncoding = 'Windows-1252'): ImportSource
    {
        $start = (string) @file_get_contents($path, false, null, 0, 64);

        if (str_starts_with($start, "PK\x03\x04")) {
            return new ReadoExport(self::jsonFromZip($path));
        }
        if (str_starts_with(ltrim($start, "\xEF\xBB\xBF \t\r\n"), '{')) {
            return new ReadoExport((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path)));
        }

        $reader = new CsvReader($path, $csvEncoding);
        if (!in_array('Titel', $reader->header(), true)) {
            throw new UnreadableExport('CSV without a "Titel" column');
        }

        return $reader;
    }

    private static function jsonFromZip(string $path): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new UnreadableExport('no zip extension on this server');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new UnreadableExport('broken ZIP');
        }
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false || !str_ends_with(strtolower($entry['name']), '.json')) {
                    continue;
                }
                if ($entry['size'] > self::MAX_JSON_BYTES) {
                    throw new UnreadableExport('JSON too large');
                }

                return (string) $zip->getFromIndex($index, self::MAX_JSON_BYTES);
            }
        } finally {
            $zip->close();
        }

        throw new UnreadableExport('ZIP without a JSON file');
    }
}
