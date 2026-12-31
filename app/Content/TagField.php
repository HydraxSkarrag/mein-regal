<?php
declare(strict_types=1);

namespace App\Content;

/**
 * Several tag names in one text field.
 *
 * Commas separate them, and some names have a comma in them: "Atlanten,
 * Karten & Pläne" arrives like that from a catalogue. Joined with commas and
 * taken apart at commas, such a name came back as two - so opening a book,
 * correcting its price and saving gave it two labels nobody had made and took
 * away the one it had.
 *
 * So a name holding a comma travels in quotation marks, the way a CSV file
 * does it: "Atlanten, Karten & Pläne", Reisen. Everything else is written as
 * it always was. public/js/tags.js reads and writes the same notation; the
 * two have to agree, and tests/tag_field_test.php runs both over one list.
 */
final class TagField
{
    /**
     * One name and the comma after it: quoted, or anything up to the comma.
     *
     * No /u, deliberately. The two characters that matter are ASCII and
     * cannot occur inside a UTF-8 sequence, and with /u a single damaged byte
     * would make the pattern fail and the book lose every tag it has.
     */
    private const NAME = '/\s*(?:"((?:[^"]|"")*)"\s*|([^,]*))(?:,|$)/';

    /** @param list<string> $names */
    public static function format(array $names): string
    {
        return implode(', ', array_map(
            static fn (string $name): string => str_contains($name, ',') || str_starts_with($name, '"')
                ? '"' . str_replace('"', '""', $name) . '"'
                : $name,
            $names
        ));
    }

    /** @return list<string> */
    public static function parse(string $field): array
    {
        preg_match_all(self::NAME, $field, $found, PREG_SET_ORDER);

        $names = [];
        foreach ($found as $match) {
            $name = trim(isset($match[2]) ? $match[2] : str_replace('""', '"', $match[1] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }
}
