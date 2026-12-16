<?php
declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;

/**
 * Reads a Reado data export: one JSON file, usually still inside its ZIP.
 *
 * It is a whole account rather than a book list - address, device tokens,
 * followers and other people's comments are in there too. Only the books and
 * the reading journal are looked at; nothing else leaves this class.
 *
 * The journal matters because the books lie about dates. A shelf carried over
 * into Reado in one go has every finished book finished on the day of the
 * move - in the export this was written for 2,484 of 2,648 - while the journal
 * kept the real days. So the journal is asked first, and a date shared by as
 * many books as no reader finishes in a day counts as unknown.
 */
final class ReadoExport implements ImportSource
{
    /** Finish dates that turned out to be the day of a move. */
    public readonly int $movedDates;

    /** @var list<ReadoBook> */
    private readonly array $books;

    /** @throws UnreadableExport when this is not a Reado export */
    public function __construct(string $json)
    {
        $data = json_decode($json, true);
        $books = is_array($data) ? ($data['library']['books'] ?? null) : null;
        if (!is_array($books)) {
            throw new UnreadableExport('JSON without library.books');
        }
        $books = array_values(array_filter($books, 'is_array'));
        $read = self::readingDays(is_array($data['newJournal'] ?? null) ? $data['newJournal'] : []);

        $finishedOn = [];
        $titles = [];
        foreach ($books as $book) {
            $day = ReadoBook::date($book['finishedOn'] ?? null);
            if ($day !== null) {
                $finishedOn[$day] = ($finishedOn[$day] ?? 0) + 1;
            }
            $key = self::seriesKey($book);
            if ($key !== null) {
                $titles[$key][] = is_string($book['title'] ?? null) ? $book['title'] : '';
            }
        }
        $words = SeriesName::spellings(array_values(array_filter(array_column($books, 'title'), 'is_string')));
        $names = [];
        foreach ($titles as $key => $volumes) {
            $names[$key] = SeriesName::restore((string) $key, $volumes, $words);
        }

        $moved = 0;
        $translated = [];
        foreach ($books as $book) {
            $id = is_string($book['primaryLookupId'] ?? null) ? $book['primaryLookupId'] : '';
            $finished = null;
            if (($book['status'] ?? null) === 'completed') {
                $finished = $read[$id]['finished'] ?? null;
                $stated = ReadoBook::date($book['finishedOn'] ?? null);
                if ($finished === null && $stated !== null) {
                    if ($finishedOn[$stated] >= BookstatsRow::BULK_THRESHOLD) {
                        $moved++;
                    } else {
                        $finished = $stated;
                    }
                }
            }

            $key = self::seriesKey($book);
            $index = $book['seriesIndex'] ?? null;
            $translated[] = new ReadoBook(
                $book,
                ReadoBook::date($book['startedOn'] ?? null) ?? $read[$id]['started'] ?? null,
                $finished,
                $key === null ? null : [
                    'name'  => $names[$key],
                    'index' => is_int($index) && $index > 0 ? $index : null,
                ]
            );
        }

        $this->books = $translated;
        $this->movedDates = $moved;
    }

    public function books(): iterable
    {
        foreach ($this->books as $position => $book) {
            yield $position + 1 => $book;
        }
    }

    /**
     * When each book was last finished, and when that reading began.
     *
     * @param  array<mixed> $journal
     * @return array<string, array{started: ?string, finished: ?string}>
     */
    private static function readingDays(array $journal): array
    {
        $entries = array_filter(
            $journal,
            static fn (mixed $entry): bool => is_array($entry)
                && is_int($entry['at'] ?? null)
                && is_string($entry['lookupId'] ?? null)
        );
        usort($entries, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        /* The oldest entries do not say how far from UTC they were written,
           and the server's own clock is no answer: it may stand in another
           country. The entries around them do say. */
        $offsets = array_filter(array_column($entries, 'timezoneOffset'), 'is_int');
        $offset = $offsets === [] ? 0 : reset($offsets);

        $days = [];
        $open = [];
        foreach ($entries as $entry) {
            $id = $entry['lookupId'];
            $offset = is_int($entry['timezoneOffset'] ?? null) ? $entry['timezoneOffset'] : $offset;
            $days[$id] ??= ['started' => null, 'finished' => null];
            if (($entry['type'] ?? null) === 'start') {
                // The first start since the book was last finished.
                if (!isset($open[$id])) {
                    $open[$id] = true;
                    $days[$id]['started'] = self::day($entry, $offset);
                }
            } elseif (($entry['type'] ?? null) === 'complete') {
                if (!isset($open[$id])) {
                    $days[$id]['started'] = null;
                }
                $days[$id]['finished'] = self::day($entry, $offset);
                unset($open[$id]);
            }
        }

        return $days;
    }

    /**
     * The day on the reader's own calendar.
     *
     * Written out in newer entries. Older ones carry the moment, and the
     * distance from UTC is counted as JavaScript does: -120 is two hours
     * ahead.
     *
     * @param array<string, mixed> $entry
     */
    private static function day(array $entry, int $offset): string
    {
        return ReadoBook::date($entry['localDate'] ?? null)
            ?? (new DateTimeImmutable('@' . (intdiv($entry['at'], 1000) - $offset * 60)))->format('Y-m-d');
    }

    /**
     * "green valley love__10__04__AAYGQ39" is the series Green Valley Love.
     *
     * The tail is the book trade's number for it, and it is left out on
     * purpose: hardcover and paperback of one series have two.
     *
     * @param array<string, mixed> $book
     */
    private static function seriesKey(array $book): ?string
    {
        $id = $book['seriesId'] ?? null;
        $key = is_string($id) ? trim(explode('__', $id, 2)[0]) : '';

        return $key !== '' ? mb_substr($key, 0, 150) : null;
    }
}
