<?php
declare(strict_types=1);

namespace App\Lookup;

/**
 * Language codes, brought to the three letters the shelf stores.
 *
 * The library catalogues hand out MARC codes - ger, eng - and those are what
 * the database holds. Google and reading apps use two letters. A code that is
 * not known here is dropped rather than stored: "xy" beside "ger" in the same
 * column would be a language the filter offers and nobody can name.
 */
final class LanguageCode
{
    private const FROM_TWO_LETTERS = [
        'ar' => 'ara',
        'ca' => 'cat',
        'da' => 'dan',
        'de' => 'ger',
        'en' => 'eng',
        'es' => 'spa',
        'fi' => 'fin',
        'fr' => 'fre',
        'it' => 'ita',
        'ja' => 'jpn',
        'la' => 'lat',
        'nl' => 'dut',
        'no' => 'nor',
        'pl' => 'pol',
        'pt' => 'por',
        'ru' => 'rus',
        'sv' => 'swe',
        'tr' => 'tur',
        'zh' => 'chi',
    ];

    public static function toMarc(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $code = strtolower(trim($raw));

        return self::FROM_TWO_LETTERS[$code]
            ?? (preg_match('/^[a-z]{3}$/', $code) === 1 ? $code : null);
    }
}
