<?php
declare(strict_types=1);

namespace App\Import;

/**
 * What an import run did, and what a human should look at afterwards.
 */
final class ImportReport
{
    private const SHORT_LIST = 100;
    /** For what has to be settled or agreed to book by book. */
    private const LONG_LIST = 500;

    public int $rows = 0;
    public int $imported = 0;
    public int $duplicates = 0;
    public int $withoutIsbn = 0;
    public int $invalidIsbn = 0;
    /** Neither a title nor an ISBN: nothing to put on a shelf. */
    public int $nameless = 0;
    public int $ambiguousAuthors = 0;
    public int $authorsCreated = 0;
    public int $tagsCreated = 0;
    public int $bulkDated = 0;
    /** Listed in the export without standing on the shelf: wishes, and books given away. */
    public int $notOwned = 0;
    /** Books the shelf already had, and how many of those had a blank to fill. */
    public int $known = 0;
    public int $filled = 0;
    /** Finish dates dropped because they are the day of a move. */
    public int $movedDates = 0;

    /** @var array<string,int> column => how many books had it filled in */
    public array $filledFields = [];
    /** @var list<string> titles added to a shelf that already had books */
    public array $added = [];
    /** @var list<string> */
    public array $newSeries = [];
    /** @var list<array{row: int, title: string, here: string, there: string}> */
    public array $differences = [];

    /** @var array<string,int> */
    public array $bulkDates = [];
    /** @var list<array{row: int, title: string, note: string}> */
    public array $review = [];
    /** @var list<string> */
    public array $errors = [];

    public int $pages = 0;
    public float $spend = 0.0;
    /** @var array<string,int> */
    public array $statuses = [];

    public function flag(int $row, string $title, string $note): void
    {
        $this->review[] = ['row' => $row, 'title' => $title, 'note' => $note];
    }

    public function differ(int $row, string $title, string $here, string $there): void
    {
        $this->differences[] = ['row' => $row, 'title' => $title, 'here' => $here, 'there' => $there];
    }

    /**
     * The report, in the interface language.
     *
     * Translated rather than written in one language, because this is read by
     * the person importing rather than by whoever wrote the code - on the
     * command line as much as in the browser. Off the web, no locale has been
     * negotiated and the translator falls back to German on its own.
     */
    public function asText(bool $dryRun): string
    {
        $lines = [];
        $lines[] = $dryRun ? t('import.dryrun') : t('import.done');
        $lines[] = str_repeat('=', 62);

        $figure = static function (string $key, int|string $value) use (&$lines): void {
            $lines[] = self::pad(t($key), 26) . sprintf('%8s', $value);
        };

        $figure('import.rows', $this->rows);
        $figure('import.imported', $this->imported);
        $figure('import.duplicates', $this->duplicates);
        // Only where they say something: a first import has none of these.
        foreach ([
            'import.known'     => $this->known,
            'import.filled'    => $this->filled,
            'import.notowned'  => $this->notOwned,
            'import.nameless'  => $this->nameless,
            'import.newseries' => count($this->newSeries),
        ] as $key => $value) {
            if ($value > 0) {
                $figure($key, $value);
            }
        }
        $figure('import.authors', $this->authorsCreated);
        $figure('import.tags', $this->tagsCreated);
        $lines[] = '';
        $figure('import.noisbn', $this->withoutIsbn);
        $figure('import.badisbn', $this->invalidIsbn);
        $figure('import.ambiguous', $this->ambiguousAuthors);
        $lines[] = '';
        $figure('import.pages', number_format($this->pages, 0, ',', '.'));
        $figure('import.value', number_format($this->spend, 2, ',', '.') . ' €');
        foreach ($this->statuses as $status => $count) {
            $lines[] = sprintf('  %-24s%8d', $status, $count);
        }

        if ($this->filledFields !== []) {
            $lines[] = '';
            $lines[] = t('import.filledfields');
            arsort($this->filledFields);
            foreach ($this->filledFields as $column => $count) {
                $lines[] = '  ' . self::pad(t('import.field.' . $column), 24) . sprintf('%8d', $count);
            }
        }

        if ($this->movedDates > 0) {
            $lines[] = '';
            $lines[] = t('import.moved', ['count' => $this->movedDates]);
        }

        if ($this->differences !== []) {
            $lines[] = '';
            $lines[] = t('import.differences', ['count' => count($this->differences)]);
            foreach (array_slice($this->differences, 0, self::LONG_LIST) as $item) {
                $lines[] = sprintf('  %-5d ', $item['row']) . self::pad($item['title'], 42) . ' '
                    . t('import.difference', ['here' => $item['here'], 'there' => $item['there']]);
            }
            self::more($lines, count($this->differences), self::LONG_LIST);
        }

        foreach (['import.addedtitles' => $this->added, 'import.serieslist' => $this->newSeries] as $key => $names) {
            if ($names !== []) {
                $lines[] = '';
                $lines[] = t($key, ['count' => count($names)]);
                foreach (array_slice($names, 0, self::LONG_LIST) as $name) {
                    $lines[] = '  ' . $name;
                }
                self::more($lines, count($names), self::LONG_LIST);
            }
        }

        if ($this->bulkDates !== []) {
            $lines[] = '';
            $lines[] = t('import.bulk', ['count' => $this->bulkDated]);
            foreach ($this->bulkDates as $date => $count) {
                $lines[] = sprintf('  %s  %5d', $date, $count);
            }
        }

        if ($this->review !== []) {
            $lines[] = '';
            $lines[] = t('import.review', ['count' => count($this->review)]);
            foreach (array_slice($this->review, 0, self::SHORT_LIST) as $item) {
                $lines[] = sprintf('  %-5d ', $item['row']) . self::pad($item['title'], 42) . ' ' . $item['note'];
            }
            self::more($lines, count($this->review), self::SHORT_LIST);
        }

        if ($this->errors !== []) {
            $lines[] = '';
            $lines[] = t('import.errors', ['count' => count($this->errors)]);
            foreach (array_slice($this->errors, 0, 20) as $error) {
                $lines[] = '  ' . $error;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** Cut and filled to a width in characters; printf counts bytes, and "ü" is two. */
    private static function pad(string $text, int $width): string
    {
        $text = mb_substr($text, 0, $width);

        return $text . str_repeat(' ', $width - mb_strlen($text));
    }

    /** @param list<string> $lines */
    private static function more(array &$lines, int $total, int $shown): void
    {
        if ($total > $shown) {
            $lines[] = '  ' . t('import.more', ['count' => $total - $shown]);
        }
    }
}
