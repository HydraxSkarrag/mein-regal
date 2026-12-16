<?php
declare(strict_types=1);

namespace App\Import;

/**
 * A series name that arrives in lower case, given its capitals back.
 *
 * Reado keeps a series under a key - "die veiled-kingdom-serie" - and the
 * export holds the key and not the name. The titles usually hold the name:
 * "The Rivaled Crown (Die Veiled-Kingdom-Serie 3)". So the spelling is taken
 * from there, the one most titles agree on. A name no title spells out is put
 * together word by word, each written as the titles of the whole export mostly
 * write it, and only a word that occurs nowhere gets its capital by rule.
 */
final class SeriesName
{
    /** Small words, which a title writes small unless they begin it. */
    private const SMALL = [
        'der', 'die', 'das', 'des', 'dem', 'den', 'ein', 'eine', 'einer', 'eines',
        'und', 'oder', 'von', 'vom', 'zu', 'zum', 'zur', 'im', 'in', 'am', 'an', 'auf',
        'aus', 'bei', 'für', 'mit', 'ohne', 'über', 'unter', 'nach', 'wider', 'ab', 'nicht',
        'the', 'a', 'of', 'and', 'or', 'to', 'for', 'with', 'on', 'at', 'by',
        'de', 'la', 'le', 'du', 'et', 'y', 'el',
    ];

    private const WORD = '/[\p{L}\p{N}][\p{L}\p{N}\'’]*/u';

    /** What gets hung onto a series to say that it is one. */
    private const SUFFIX = '/[- ](?:reihe|serie|saga|trilogie|dilogie)$/u';

    /**
     * How each word is mostly written inside a title. Not at its beginning,
     * where a capital says nothing about the word.
     *
     * @param  list<string> $titles
     * @return array<string, string> lower case => as written
     */
    public static function spellings(array $titles): array
    {
        $counts = [];
        foreach ($titles as $title) {
            foreach (preg_split('/[.:!?–|]+/u', $title) ?: [] as $phrase) {
                preg_match_all(self::WORD, $phrase, $match);
                foreach (array_slice($match[0], 1) as $word) {
                    if (mb_strlen($word) === 1 || $word !== mb_strtoupper($word)) {
                        $lower = mb_strtolower($word);
                        $counts[$lower][$word] = ($counts[$lower][$word] ?? 0) + 1;
                    }
                }
            }
        }

        $spellings = [];
        foreach ($counts as $lower => $found) {
            arsort($found);
            $usual = (string) array_key_first($found);
            // A small letter once or twice is somebody's slip, not a habit.
            if ($usual === (string) $lower && $found[$usual] < 3) {
                continue;
            }
            $spellings[(string) $lower] = $usual;
        }

        return $spellings;
    }

    /**
     * @param list<string>          $titles the titles of its volumes
     * @param array<string, string> $words  see spellings()
     */
    public static function restore(string $key, array $titles, array $words = []): string
    {
        $key = trim($key);
        $spelled = self::fromTitles($key, $titles);
        if ($spelled !== null) {
            return $spelled;
        }

        /* "das reich der sieben höfe-reihe", and the titles say "Das Reich der
           sieben Höfe". The name is theirs, the suffix is not. */
        $base = self::withoutSuffix($key);
        if ($base !== $key) {
            $spelled = self::fromTitles($base, $titles);
            if ($spelled !== null) {
                return $spelled . self::capitalise(mb_substr($key, mb_strlen($base)), []);
            }
        }

        return self::capitalise($key, $words);
    }

    public static function withoutSuffix(string $name): string
    {
        $base = preg_replace(self::SUFFIX, '', mb_strtolower($name)) ?? $name;

        // Cut by length, so that what is left keeps the spelling it had.
        return $base === '' ? $name : mb_substr($name, 0, mb_strlen($base));
    }

    /** @param list<string> $titles */
    private static function fromTitles(string $key, array $titles): ?string
    {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote(self::plainMarks($key), '/') . '(?![\p{L}\p{N}])/iu';

        $spellings = [];
        foreach ($titles as $title) {
            $plain = self::plainMarks($title);
            if (preg_match($pattern, $plain, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            // Found in the plain copy, taken from the title as printed.
            $found = mb_substr($title, mb_strlen(substr($plain, 0, $match[0][1])), mb_strlen($match[0][0]));
            /* All small says nothing the key did not, and all capitals is a
               publisher's typography rather than a name. */
            if ($found === mb_strtolower($found) || $found === mb_strtoupper($found)) {
                continue;
            }
            $spellings[$found] = ($spellings[$found] ?? 0) + 1;
        }
        if ($spellings === []) {
            return null;
        }
        arsort($spellings);

        return (string) array_key_first($spellings);
    }

    /** @param array<string, string> $words */
    private static function capitalise(string $name, array $words): string
    {
        $first = true;

        return preg_replace_callback(
            self::WORD,
            static function (array $match) use (&$first, $words): string {
                $word = $match[0];
                $isFirst = $first;
                $first = false;
                if (preg_match('/^(?:i{1,3}|iv|vi{0,3}|ix|x)$/', $word) === 1 && !$isFirst) {
                    return mb_strtoupper($word);
                }
                if (!$isFirst && in_array($word, self::SMALL, true)) {
                    return $word;
                }
                if (!$isFirst && isset($words[$word])) {
                    return $words[$word];
                }

                return mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1);
            },
            $name
        ) ?? $name;
    }

    /** One kind of apostrophe and one kind of dash, length unchanged. */
    private static function plainMarks(string $text): string
    {
        return strtr($text, ['’' => "'", '‘' => "'", '´' => "'", '–' => '-', '−' => '-', '‑' => '-']);
    }
}
