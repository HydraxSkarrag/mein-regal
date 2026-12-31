<?php
declare(strict_types=1);

namespace App\Import;

use App\Core\ErrorLog;
use App\Core\Formatter;
use App\Core\Text;
use App\Lookup\Binding;
use App\Repository\AuthorRepository;
use App\Repository\BookRepository;
use App\Repository\ImportLogRepository;
use App\Repository\SeriesRepository;
use App\Repository\TagRepository;
use PDO;
use Throwable;

/**
 * Imports a collection from another product's export.
 *
 * Runs in two passes. The first only counts acquisition dates, because a date
 * shared by hundreds of books is not an acquisition date at all but the day
 * the shelf was typed in; those books are flagged so statistics can leave them
 * out. The second pass does the actual work.
 *
 * A book the shelf already has is recognised and completed, never added
 * again and never overwritten: what is blank here is filled, and where the
 * two disagree about a reading status or a rating the report says so and the
 * shelf keeps its own.
 *
 * The whole thing can run without writing anything, which is how it should be
 * run first: the report names every duplicate, every missing ISBN and every
 * author field that could not be read with confidence.
 */
final class Importer
{
    /** What an import may fill in on a book that is already here. */
    private const FILLABLE = [
        'publisher', 'published_year', 'page_count', 'language', 'binding',
        'price', 'acquisition_type', 'acquired_at', 'notes',
    ];

    private readonly ImportLogRepository $log;
    private readonly SeriesRepository $series;

    /** @var array<string, int> slug => id, 0 where a dry run would have made one */
    private array $seriesIds = [];
    /** @var array<int, true> the ones this run made */
    private array $seriesMade = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly BookRepository $books,
        private readonly AuthorRepository $authors,
        private readonly TagRepository $tags,
    ) {
        $this->log = new ImportLogRepository($pdo);
        $this->series = new SeriesRepository($pdo);
    }

    public function run(ImportSource $source, int $ownerId, bool $dryRun = true): ImportReport
    {
        $report = new ImportReport();
        $bulkDates = $this->findBulkDates($source);
        $report->bulkDates = $bulkDates;
        $report->movedDates = $source instanceof ReadoExport ? $source->movedDates : 0;

        $runId = bin2hex(random_bytes(16));
        $seen = [];
        $matched = [];
        $this->seriesIds = [];
        $this->seriesMade = [];

        if (!$dryRun) {
            $this->pdo->beginTransaction();
        }

        try {
            $shelf = new ShelfIndex($this->books, $this->authors, $ownerId);

            foreach ($source->books() as $number => $book) {
                $report->rows++;
                $title = $book->title();
                $isbn = $book->isbn13();

                if (!$book->isOwned()) {
                    $report->notOwned++;
                    $report->flag($number, $title, t('import.note.notowned'));
                    continue;
                }

                /* A toy scanned along with the books: an article number the book
                   trade does not know, and no name. Kept, it would be a tile
                   that says "(untitled)" and can never say more. */
                if ($isbn === null && $title === BookRepository::UNTITLED) {
                    $report->nameless++;
                    $report->flag($number, $title, t('import.note.nameless', ['isbn' => $book->rawIsbn()]));
                    continue;
                }

                if ($isbn === null) {
                    if ($book->rawIsbn() !== '') {
                        $report->invalidIsbn++;
                        $report->flag($number, $title, t('import.note.badisbn', ['isbn' => $book->rawIsbn()]));
                    } else {
                        $report->withoutIsbn++;
                    }
                }

                // Duplicate detection: by ISBN where there is one, otherwise by
                // title plus first author - six titles genuinely repeat.
                $fingerprints = $isbn !== null
                    ? $book->isbns()
                    : [Text::fold($title) . '|' . Text::fold($book->authors()['names'][0] ?? '')];
                $twin = null;
                foreach ($fingerprints as $fingerprint) {
                    $twin ??= $seen[$fingerprint] ?? null;
                }
                if ($twin !== null) {
                    $report->duplicates++;
                    $report->flag($number, $title, t('import.note.twin', ['row' => $twin]));
                    continue;
                }
                foreach ($fingerprints as $fingerprint) {
                    $seen[$fingerprint] = $number;
                }

                $columns = $book->columns();
                $isBulk = $columns['acquired_at'] !== null && isset($bulkDates[$columns['acquired_at']]);

                $authors = $book->authors();
                if ($authors['ambiguous']) {
                    $report->ambiguousAuthors++;
                    $report->flag($number, $title, t('import.note.authors', ['field' => $book->rawAuthors()]));
                }

                $hit = $shelf->find($book);
                if ($hit['unclear']) {
                    $report->flag($number, $title, t('import.note.unclear'));
                }
                if ($hit['id'] !== null) {
                    if (isset($matched[$hit['id']])) {
                        $report->duplicates++;
                        $report->flag($number, $title, t('import.note.twin', ['row' => $matched[$hit['id']]]));
                        continue;
                    }
                    $matched[$hit['id']] = $number;
                    $report->known++;
                    if ($hit['byTitle']) {
                        $report->flag($number, $title, t('import.note.bytitle'));
                    }
                    $changed = $this->complete($ownerId, $hit['id'], $book, $number, $isBulk, $dryRun, $report);
                    if (!$dryRun) {
                        $this->log->record($runId, $number, $isbn, $title, $changed ? 'filled' : 'duplicate', null);
                    }
                    continue;
                }

                if ($isBulk) {
                    $report->bulkDated++;
                }
                $report->pages += $columns['page_count'] ?? 0;
                $report->spend += $columns['price'] ?? 0.0;
                $status = $columns['reading_status'];
                $report->statuses[$status] = ($report->statuses[$status] ?? 0) + 1;
                $report->imported++;
                if (!$shelf->isEmpty()) {
                    $report->added[] = $title . ($title === BookRepository::UNTITLED ? ' ' . $isbn : '');
                }
                $series = $this->seriesColumns($ownerId, $book, $dryRun, $report);

                if ($book->unreadableGenre() !== null) {
                    $report->flag($number, $title, t('import.note.genre', ['genre' => $book->unreadableGenre()]));
                }

                if ($dryRun) {
                    continue;
                }

                $bookId = $this->books->insert($ownerId, [
                    ...$columns,
                    ...$series,
                    'acquired_at_is_bulk' => $isBulk ? 1 : 0,
                ]);
                $this->linkAuthors($ownerId, $bookId, $authors['names'], $report);

                $genre = $book->genre();
                if ($genre !== null) {
                    $tagId = $this->tags->findOrCreate($ownerId, $genre, $tagCreated);
                    if ($tagCreated) {
                        $report->tagsCreated++;
                    }
                    $this->tags->link($bookId, $tagId);
                }

                $this->log->record($runId, $number, $isbn, $title, 'imported', null);
            }

            if (!$dryRun) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if (!$dryRun && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            ErrorLog::record($e, 'reading in an export');
            $report->errors[] = $e->getMessage();
        }

        return $report;
    }

    /** Fill what is blank on a book that is already here. True if anything was. */
    private function complete(
        int $ownerId,
        int $bookId,
        ImportedBook $book,
        int $number,
        bool $isBulk,
        bool $dryRun,
        ImportReport $report
    ): bool {
        $mine = $this->books->findById($ownerId, $bookId) ?? [];
        $theirs = $book->columns();
        $blank = static fn (string $column): bool => ($mine[$column] ?? null) === null || $mine[$column] === '';

        $updates = [];
        foreach (self::FILLABLE as $column) {
            // A day the shelf was typed in on is no news about this book.
            if ($column === 'acquired_at' && $isBulk) {
                continue;
            }
            if ($blank($column) && ($theirs[$column] ?? null) !== null) {
                $updates[$column] = $theirs[$column];
            }
        }
        if (($mine['title'] ?? '') === BookRepository::UNTITLED && $theirs['title'] !== BookRepository::UNTITLED) {
            $updates['title'] = $theirs['title'];
        }
        if ($blank('isbn13') && $theirs['isbn13'] !== null) {
            $updates['isbn13'] = $theirs['isbn13'];
        }
        // A playing time belongs to the recording, not to the paperback.
        if ($blank('audio_minutes') && $theirs['audio_minutes'] !== null
            && ($updates['binding'] ?? $mine['binding'] ?? null) === Binding::AUDIOBOOK) {
            $updates['audio_minutes'] = $theirs['audio_minutes'];
        }

        $updates += $this->readingUpdates($mine, $theirs, $number, $report);

        if ($blank('series_id') && $blank('series_index')) {
            $updates += $this->seriesColumns($ownerId, $book, $dryRun, $report);
        }

        $names = $book->authors()['names'];
        $addAuthors = $names !== [] && $this->authors->contributorsOf($ownerId, [$bookId]) === [];

        foreach (array_keys($updates) as $column) {
            if ($column !== 'series_index') {
                $report->filledFields[$column] = ($report->filledFields[$column] ?? 0) + 1;
            }
        }
        if ($addAuthors) {
            $report->filledFields['authors'] = ($report->filledFields['authors'] ?? 0) + 1;
        }
        if ($updates === [] && !$addAuthors) {
            return false;
        }
        $report->filled++;

        if (!$dryRun) {
            $this->books->update($ownerId, $bookId, $updates);
            if ($addAuthors) {
                $this->linkAuthors($ownerId, $bookId, $names, $report);
            }
        }

        return true;
    }

    /**
     * Rating and dates, where both sides mean the same reading.
     *
     * "Unread" here and "read" there is a disagreement a program cannot
     * settle, and a finish date on an unread book would be worse than none.
     * So nothing is taken then, and the line in the report carries what there
     * is to know for settling it by hand.
     *
     * @param  array<string, mixed> $mine
     * @param  array<string, mixed> $theirs
     * @return array<string, mixed>
     */
    private function readingUpdates(array $mine, array $theirs, int $number, ImportReport $report): array
    {
        $title = (string) ($mine['title'] ?? '');
        $status = (string) ($mine['reading_status'] ?? BookRepository::STATUS_UNREAD);
        if ($status !== $theirs['reading_status']) {
            $there = [t('status.' . $theirs['reading_status'])];
            if ($theirs['finished_at'] !== null) {
                $there[] = $theirs['finished_at'];
            }
            if ($theirs['rating'] !== null) {
                $there[] = t('import.stars', ['stars' => self::stars($theirs['rating'])]);
            }
            $report->differ($number, $title, t('status.' . $status), implode(', ', $there));

            return [];
        }

        $updates = [];
        $rating = (float) ($mine['rating'] ?? 0);
        if ($theirs['rating'] !== null) {
            if ($rating <= 0.0) {
                $updates['rating'] = $theirs['rating'];
            } elseif ($rating !== (float) $theirs['rating']) {
                $report->differ(
                    $number,
                    $title,
                    t('import.stars', ['stars' => self::stars($rating)]),
                    t('import.stars', ['stars' => self::stars($theirs['rating'])])
                );
            }
        }

        $finished = ($mine['finished_at'] ?? null) ?: null;
        if ($finished === null && $theirs['finished_at'] !== null) {
            $finished = $updates['finished_at'] = $theirs['finished_at'];
        }
        if ((($mine['started_at'] ?? null) ?: null) === null && $theirs['started_at'] !== null
            && ($finished === null || $theirs['started_at'] <= $finished)) {
            $updates['started_at'] = $theirs['started_at'];
        }
        // The same the other way round: no reading ends before it began.
        if (isset($updates['finished_at']) && ($mine['started_at'] ?? null)
            && $mine['started_at'] > $updates['finished_at']) {
            unset($updates['finished_at']);
        }

        return $updates;
    }

    private static function stars(int|float|string $rating): string
    {
        return (string) (Formatter::stars($rating)['text'] ?? '');
    }

    /**
     * The series as columns, made if the shelf has none of that name.
     *
     * Made, although a catalogue record may not make one (see
     * SeriesRepository::findByName): this list was kept by the shelf's owner
     * and is imported by them on purpose, after a report that names every
     * series it would add.
     *
     * @return array<string, int>
     */
    private function seriesColumns(int $ownerId, ImportedBook $book, bool $dryRun, ImportReport $report): array
    {
        $series = $book->series();
        if ($series === null) {
            return [];
        }
        $name = $series['name'];

        $slug = Text::slug($name, 190);
        if ($slug === '') {
            return [];
        }

        if (!isset($this->seriesIds[$slug])) {
            /* "Die Duftapotheke-Reihe" is the Duftapotheke already here - here
               before this run, that is. Otherwise the order of the file would
               decide whether two series of one export become one. */
            $short = $this->series->findByName($ownerId, SeriesName::withoutSuffix($name));
            $id = $this->series->findByName($ownerId, $name)
                ?? (isset($this->seriesMade[$short ?? 0]) ? null : $short);
            if ($id === null) {
                $report->newSeries[] = $name;
                $id = $dryRun ? 0 : (int) $this->series->findOrCreate($ownerId, $name);
                $this->seriesMade[$id] = true;
            }
            $this->seriesIds[$slug] = $id;
        }

        return ['series_id' => $this->seriesIds[$slug]] + ($series['index'] === null ? [] : ['series_index' => $series['index']]);
    }

    /** @param list<string> $names */
    private function linkAuthors(int $ownerId, int $bookId, array $names, ImportReport $report): void
    {
        foreach ($names as $position => $name) {
            /* The export writes the role into the author field, so
             * "Eva Gebhardt (Ill.)" arrives as one string. Taking it
             * whole left the marker in the name for good and filed
             * every link under 'author' - the role column existed and
             * was never once used. */
            ['name' => $person, 'role' => $role] = Text::splitRole($name);

            $authorId = $this->authors->findOrCreate($ownerId, $person, $created);
            if ($created) {
                $report->authorsCreated++;
            }
            $this->authors->link($bookId, $authorId, $role, $position);
        }
    }

    /**
     * Dates carrying so many books that they cannot be acquisition dates.
     *
     * A threshold and nothing else: no date is named in the code, and neither
     * is any product. Twenty-five books bought on one day is a bookshop
     * spree; twenty-five books recorded on one day is an afternoon spent
     * cataloguing a shelf that was already there. The second is common and
     * the first is not, which is the whole of the rule.
     *
     * In the export this was written for, 431 books share 23.02.2022 and
     * several hundred more a handful of days around it - but a shelf typed in
     * by hand over one evening produces exactly the same shape, and the
     * wording the flag carries says so rather than naming where the file came
     * from.
     *
     * @return array<string,int> date => count, highest first
     */
    public function findBulkDates(ImportSource $source, int $threshold = BookstatsRow::BULK_THRESHOLD): array
    {
        $counts = [];
        foreach ($source->books() as $book) {
            $date = $book->columns()['acquired_at'];
            if ($date !== null) {
                $counts[$date] = ($counts[$date] ?? 0) + 1;
            }
        }

        $bulk = array_filter($counts, static fn (int $n): bool => $n >= $threshold);
        arsort($bulk);

        return $bulk;
    }
}
