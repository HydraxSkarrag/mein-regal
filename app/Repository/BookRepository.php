<?php
declare(strict_types=1);

namespace App\Repository;

use App\Core\Dialect;
use App\Core\Isbn;
use App\Core\Text;
use PDO;

/**
 * Books. Every query filters on owner_id - always, even while there is one
 * owner - so a second collection is a matter of inserting a user, not of
 * revisiting every query in the application.
 */
final class BookRepository
{
    /** What a book is called while nobody knows its title. */
    public const UNTITLED = '(untitled)';

    public const STATUS_READ      = 'read';
    public const STATUS_UNREAD    = 'unread';
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_READING   = 'reading';

    public const ACQUIRED_PURCHASE   = 'purchase';
    public const ACQUIRED_REVIEW     = 'review_copy';
    public const ACQUIRED_GIFT       = 'gift';
    public const ACQUIRED_PRIZE      = 'prize';
    public const ACQUIRED_LOAN       = 'loan';
    public const ACQUIRED_SWAP       = 'swap';

    private readonly Dialect $dialect;

    public function __construct(private readonly PDO $pdo)
    {
        $this->dialect = new Dialect($pdo);
    }

    /** @param array<string,mixed> $data */
    public function insert(int $ownerId, array $data): int
    {
        $data['owner_id'] = $ownerId;
        $data['slug'] = $this->uniqueSlug($data['title'] ?? '', $data['isbn13'] ?? null);

        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO books (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        $this->pdo->prepare($sql)->execute(array_values($data));

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Update a book. Only the named columns are touched, and only for a book
     * this owner actually has - the owner check is in the WHERE clause rather
     * than left to the caller.
     *
     * @param array<string,mixed> $data
     */
    public function update(int $ownerId, int $bookId, array $data): bool
    {
        $allowed = [
            'isbn13', 'isbn10', 'title', 'subtitle', 'publisher', 'published_year',
            'page_count', 'language', 'binding', 'price', 'acquisition_type',
            'acquired_at', 'reading_status', 'started_at', 'finished_at',
            'rating', 'notes', 'audio_minutes', 'review_url',
            /* Resolved before it gets here: the form posts a series name, the
               controller turns it into an id of a series this owner has. A
               raw id off a form would be somebody else's series. */
            'series_id', 'series_index', 'series_index_end',
        ];
        $data = array_intersect_key($data, array_flip($allowed));
        if ($data === []) {
            return false;
        }

        /* The address follows the name.
         *
         * It used to be worked out once, when the book was inserted, and
         * never again - so a book whose title was corrected kept the old one
         * for good. Three books on one shelf were called Drachenzwielicht and
         * still lived at /book/152-die-156-chronik-der-drachenlanze-…, which
         * is the wrong title and a catalogue's sorting marks, in the address
         * bar, permanently.
         *
         * The price is named rather than hidden: an address that changes is
         * an address somebody may have written down. Links to a renamed book
         * stop working, and this shelf has a blog next to it that links to
         * book pages. That is a trade the owner made deliberately - the way
         * to have both would be a table of former addresses to redirect
         * from, which is a bigger thing than this.
         *
         * Both halves count: the slug is the title and the ISBN, so
         * correcting a mistyped ISBN moves the book too.
         */
        if (array_key_exists('title', $data) || array_key_exists('isbn13', $data)) {
            $current = $this->findById($ownerId, $bookId);
            if ($current !== null) {
                /* Whether the field was given, not whether it holds something:
                   taking an ISBN away is given as null, and with ?? that read
                   as "not mentioned" and left the number in the address until
                   the next save. */
                $slug = $this->uniqueSlug(
                    (string) ($data['title'] ?? $current['title'] ?? ''),
                    self::asIsbn(array_key_exists('isbn13', $data) ? $data['isbn13'] : ($current['isbn13'] ?? null)),
                    $bookId
                );
                if ($slug !== ($current['slug'] ?? null)) {
                    $data['slug'] = $slug;
                }
            }
        }

        $assignments = [];
        foreach (array_keys($data) as $column) {
            $assignments[] = $column . ' = ?';
        }
        $assignments[] = 'updated_at = ?';

        $values = array_values($data);
        $values[] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $values[] = $bookId;
        $values[] = $ownerId;

        $statement = $this->pdo->prepare(
            'UPDATE books SET ' . implode(', ', $assignments) . ' WHERE id = ? AND owner_id = ?'
        );
        $statement->execute($values);

        return $statement->rowCount() > 0;
    }

    /** An ISBN column holds a string or nothing; anything else is nothing. */
    private static function asIsbn(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * Remove a book and everything hanging off it.
     *
     * Returns the cover paths so the caller can delete the files - the
     * repository owns rows, not the filesystem, and a repository that
     * quietly unlinks files is a repository nobody can test.
     *
     * People and tags left without any book are cleared out too. Without
     * that, giving a book away leaves its author in the list forever, and the
     * genre sidebar slowly fills with entries that match nothing.
     *
     * @return array{deleted: bool, coverPaths: list<string>}
     */
    public function delete(int $ownerId, int $bookId): array
    {
        $book = $this->findById($ownerId, $bookId);
        if ($book === null) {
            return ['deleted' => false, 'coverPaths' => []];
        }

        $covers = $this->pdo->prepare('SELECT path FROM covers WHERE book_id = ? AND path IS NOT NULL');
        $covers->execute([$bookId]);
        $paths = array_values(array_filter(
            array_map(static fn (array $row): string => (string) $row['path'], $covers->fetchAll())
        ));

        $this->pdo->prepare('DELETE FROM covers WHERE book_id = ?')->execute([$bookId]);
        $this->pdo->prepare('DELETE FROM book_authors WHERE book_id = ?')->execute([$bookId]);
        $this->pdo->prepare('DELETE FROM book_tags WHERE book_id = ?')->execute([$bookId]);

        $statement = $this->pdo->prepare('DELETE FROM books WHERE id = ? AND owner_id = ?');
        $statement->execute([$bookId, $ownerId]);
        $deleted = $statement->rowCount() > 0;

        if ($deleted) {
            $this->pdo->prepare(
                'DELETE FROM authors WHERE owner_id = ?
                  AND NOT EXISTS (SELECT 1 FROM book_authors ba WHERE ba.author_id = authors.id)'
            )->execute([$ownerId]);
            /* Not a removed tag, even with nothing left on it. It is the
               record of a decision - "this name is not wanted", "this name
               means that one" - and an import that finds no record makes the
               name again. Deleting the last book carrying one would otherwise
               quietly undo the decision. */
            $this->pdo->prepare(
                'DELETE FROM tags WHERE owner_id = ? AND dropped_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM book_tags bt WHERE bt.tag_id = tags.id)'
            )->execute([$ownerId]);
        }

        return ['deleted' => $deleted, 'coverPaths' => $paths];
    }

    public function findById(int $ownerId, int $bookId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM books WHERE id = ? AND owner_id = ?');
        $statement->execute([$bookId, $ownerId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** Replace the whole contributor list for a book. */
    public function replaceAuthors(int $ownerId, int $bookId, array $people, AuthorRepository $authors): void
    {
        $this->pdo->prepare('DELETE FROM book_authors WHERE book_id = ?')->execute([$bookId]);
        foreach ($people as $position => $person) {
            $authorId = $authors->findOrCreate($ownerId, $person['name']);
            $authors->link($bookId, $authorId, $person['role'], $position);
        }
    }

    /** Replace the whole tag list for a book. */
    /**
     * @param list<string> $names      every tag the book should carry
     * @param list<string> $asGenre    of those, the ones to create as genres
     *                                 rather than labels - ignored for any
     *                                 that already exist, which keep the kind
     *                                 they have
     */
    public function replaceTags(
        int $ownerId,
        int $bookId,
        array $names,
        TagRepository $tags,
        array $asGenre = []
    ): void {
        // Compared folded, because the list of genres comes back from a form
        // and "High Fantasy" there has to match "high fantasy" here.
        $genres = [];
        foreach ($asGenre as $name) {
            $genres[Text::slug($name, 190)] = true;
        }

        /* Only the links of tags in use. The form shows those and nothing
           else, so those are what it can speak about. A removed tag's link
           stays where it is: taking it away on every save would mean that
           editing a book's price quietly makes "restore" bring the tag back
           on one book fewer. */
        $this->pdo->prepare(
            'DELETE FROM book_tags WHERE book_id = ?
                AND tag_id NOT IN (SELECT id FROM tags WHERE dropped_at IS NOT NULL)'
        )->execute([$bookId]);
        /* A name that was removed is not taken here. The field says so as it
           is typed and the save says so afterwards, and keeping it out of
           sight anyway - which is what link() does for a book arriving from
           a catalogue - would make both of them untrue. Asked of the same
           method that writes the message, so the two cannot disagree. */
        $refused = array_flip($tags->refusedAmong($ownerId, $names));
        foreach ($names as $name) {
            if (isset($refused[$name])) {
                continue;
            }
            $created = null;
            $tagId = $tags->findOrCreate(
                $ownerId,
                $name,
                $created,
                isset($genres[Text::slug($name, 190)]) ? TagRepository::KIND_GENRE : TagRepository::KIND_LABEL
            );
            $tags->link($bookId, $tagId);
        }
    }

    public function findByIsbn(int $ownerId, string $isbn13): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM books WHERE owner_id = ? AND isbn13 = ?');
        $statement->execute([$ownerId, $isbn13]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    public function findBySlug(int $ownerId, string $slug): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM books WHERE owner_id = ? AND slug = ?');
        $statement->execute([$ownerId, $slug]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * A title alone is not unique - six titles repeat in the collection - so
     * the ISBN is appended when one is available, and a counter otherwise.
     *
     * $exceptId is the book being renamed. Without it a book asking for the
     * address it already has would be told the address is taken, and would
     * get "-2" glued on - once per save, forever.
     */
    public function uniqueSlug(string $title, ?string $isbn13, ?int $exceptId = null): string
    {
        $base = Text::slug($title, 120);
        $candidate = $isbn13 !== null ? $base . '-' . $isbn13 : $base;

        $sql = 'SELECT 1 FROM books WHERE slug = ?' . ($exceptId === null ? '' : ' AND id <> ?');
        $statement = $this->pdo->prepare($sql);
        $parameters = $exceptId === null ? [] : [$exceptId];

        $statement->execute([$candidate, ...$parameters]);
        if ($statement->fetchColumn() === false) {
            return $candidate;
        }

        for ($suffix = 2; $suffix < 500; $suffix++) {
            $next = $candidate . '-' . $suffix;
            $statement->execute([$next, ...$parameters]);
            if ($statement->fetchColumn() === false) {
                return $next;
            }
        }

        return $candidate . '-' . bin2hex(random_bytes(4));
    }

    /**
     * The shelf listing.
     *
     * @param array{search?: string, status?: string, series?: string, tag?: string, author?: string, rating?: int, language?: string, cover?: string, isbn?: string, missing?: string, sort?: string, dir?: string} $filters
     * @return array{rows: list<array<string,mixed>>, total: int}
     */
    /**
     * What each sort is, which way it runs by default, and what to do with
     * books that have nothing in that column.
     *
     * The natural direction is the one somebody means when they pick the
     * sort without saying more: newest first for a date, A to Z for a title.
     * It can be turned round, and turning it round must not drag the books
     * with an empty column to the top - "no rating" is not the best rating,
     * and 229 undated books at the head would bury what the sort is about.
     *
     * @var array<string, array{0: string, 1: string, 2: ?string, 3: string}>
     *      column, natural direction, "is empty" test, tie-breaker
     */
    private const SORTS = [
        'recent'   => ['b.created_at', 'DESC', null, 'b.id DESC'],
        'acquired' => ['b.acquired_at', 'DESC', 'b.acquired_at IS NULL', 'b.title ASC'],
        'title'    => ['b.title', 'ASC', null, 'b.id ASC'],
        'year'     => ['b.published_year', 'DESC', 'b.published_year IS NULL', 'b.title ASC'],
        'rating'   => ['b.rating', 'DESC', 'b.rating IS NULL', 'b.title ASC'],
        'read'     => ['b.finished_at', 'DESC', 'b.finished_at IS NULL', 'b.title ASC'],
        /* Two columns, and the order of the two is the whole point: the
           series first, the volume within it second. Sorting by the volume
           first lines up every book numbered 1 from every series, then every
           book numbered 2 - which is not what anybody means by "by series".
           
           Ascending by nature, unlike every other sort here, because a
           series is read from volume one and "newest first" is what a series
           is not. */
        'series'   => ['b.series_id, b.series_index', 'ASC', 'b.series_id IS NULL', 'b.title ASC'],
    ];

    /** @return list<string> the sorts the shelf offers, in the order it offers them */
    public static function sorts(): array
    {
        return array_keys(self::SORTS);
    }

    /** Which way a sort runs when nobody has said otherwise. */
    public static function naturalDirection(string $sort): string
    {
        return strtolower(self::SORTS[$sort][1] ?? 'DESC');
    }

    private static function orderBy(string $sort, string $direction): string
    {
        [$column, $natural, $emptyTest, $tieBreak] = self::SORTS[$sort] ?? self::SORTS['recent'];

        $direction = strtoupper($direction) === 'ASC' || strtoupper($direction) === 'DESC'
            ? strtoupper($direction)
            : $natural;

        // The empty test first and always ascending: 0 before 1 puts the
        // books that have a value ahead of the ones that do not, whichever
        // way the values themselves are being read.
        $parts = $emptyTest === null ? [] : [$emptyTest . ' ASC'];
        // A sort may name more than one column - "by series" is the series
        // and then the volume in it - and the direction belongs to all of
        // them, or turning it round would reverse half a sort.
        foreach (explode(', ', $column) as $part) {
            $parts[] = $part . ' ' . $direction;
        }
        $parts[] = $tieBreak;

        return implode(', ', $parts);
    }

    public function search(int $ownerId, array $filters = [], int $limit = 60, int $offset = 0): array
    {
        [$where, $parameters] = $this->buildWhere($ownerId, $filters);

        $countStatement = $this->pdo->prepare("SELECT COUNT(DISTINCT b.id) FROM books b {$where['join']} WHERE {$where['sql']}");
        $countStatement->execute($parameters);
        $total = (int) $countStatement->fetchColumn();

        $order = self::orderBy((string) ($filters['sort'] ?? 'recent'), (string) ($filters['dir'] ?? ''));

        $sql = "SELECT DISTINCT b.* FROM books b {$where['join']} WHERE {$where['sql']}
                ORDER BY {$order} LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset;
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return ['rows' => $statement->fetchAll(), 'total' => $total];
    }

    /**
     * How many books a filter finds, without fetching them.
     *
     * The dashboard's gap counts go through here, each with the filter its
     * number links to. They used to be queries of their own, written to
     * mean the same as the filters and kept in step by a comment - a number
     * that leads to a list saying something else is worse than no number.
     *
     * @param array<string,mixed> $filters
     */
    public function countMatching(int $ownerId, array $filters): int
    {
        [$where, $parameters] = $this->buildWhere($ownerId, $filters);
        $statement = $this->pdo->prepare("SELECT COUNT(DISTINCT b.id) FROM books b {$where['join']} WHERE {$where['sql']}");
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /**
     * How many acquisition dates are a bulk cataloguing day.
     *
     * Not "how many came from Bookstats". The flag is set by a pattern - a
     * date carried by more books than a day of buying could hold - so it says
     * the same true thing about a shelf typed in over one evening as it does
     * about an export from somewhere else.
     */
    public function countBulkDated(int $ownerId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM books WHERE owner_id = ? AND acquired_at_is_bulk = 1'
        );
        $statement->execute([$ownerId]);

        return (int) $statement->fetchColumn();
    }

    /** @return list<array{id: int, title: string, slug: string, isbn13: ?string, created_at: string}> */
    public function recentlyAdded(int $ownerId, int $limit = 8): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, title, slug, isbn13, created_at FROM books
              WHERE owner_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
        $statement->execute([$ownerId]);

        return $statement->fetchAll();
    }

    /** More words than this narrow nothing down and only make the query longer. */
    private const MAX_WORDS = 10;

    /**
     * What was typed into the search field, as the things to look for.
     *
     * An ISBN is one thing however it is written. The book page prints it
     * with hyphens and the shelf stores it without, so copying it from one
     * into the other found nothing; with blanks it would now fall into five
     * words. The ten-digit form is turned into the thirteen that are stored.
     *
     * @return list<array{0: string, 1: string}> a word, and how the ISBN column would hold it
     */
    private static function searchWords(string $typed): array
    {
        $typed = trim($typed);
        if ($typed === '') {
            return [];
        }
        if (preg_match('/^[0-9][0-9\s-]{8,}[0-9Xx]$/', $typed) === 1) {
            $isbn = Isbn::normalize($typed) ?? (string) preg_replace('/[^0-9]/', '', $typed);

            return [[$isbn, $isbn]];
        }

        $words = [];
        foreach (preg_split('/\s+/u', $typed) ?: [$typed] as $word) {
            // "Funke, Cornelia" is a name and a comma, not a word ending in one.
            $word = rtrim($word, ',;');
            if ($word === '') {
                continue;
            }
            // The first part of an ISBN, hyphens and all, is one still.
            $words[] = [$word, preg_match('/^97[89]-[0-9-]*$/', $word) === 1 ? str_replace('-', '', $word) : $word];
        }

        return $words === [] ? [[$typed, $typed]] : array_slice($words, 0, self::MAX_WORDS);
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{0: array{sql: string, join: string}, 1: list<mixed>}
     */
    private function buildWhere(int $ownerId, array $filters): array
    {
        $conditions = ['b.owner_id = ?'];
        $parameters = [$ownerId];
        $join = '';

        /* Every word has to be found, each of them anywhere. The words used
           to be one piece of text, so "Rowling Harry Potter" looked for a
           title or a name with exactly that in it and there is none - the
           author stands in one place and the title in another. */
        foreach (self::searchWords((string) ($filters['search'] ?? '')) as [$word, $isbn]) {
            $escape = " ESCAPE '" . Dialect::LIKE_ESCAPE . "'";
            $conditions[] = "(b.title LIKE ?{$escape} OR b.subtitle LIKE ?{$escape} OR b.isbn13 LIKE ?{$escape}"
                . ' OR EXISTS (SELECT 1 FROM book_authors ba2 JOIN authors a2 ON a2.id = ba2.author_id'
                . "            WHERE ba2.book_id = b.id AND a2.name LIKE ?{$escape})"
                . " OR EXISTS (SELECT 1 FROM series s2 WHERE s2.id = b.series_id AND s2.name LIKE ?{$escape}))";
            $like = '%' . Dialect::escapeLike($word) . '%';
            array_push($parameters, $like, $like, '%' . Dialect::escapeLike($isbn) . '%', $like, $like);
        }
        if (($filters['status'] ?? '') !== '') {
            $conditions[] = 'b.reading_status = ?';
            $parameters[] = $filters['status'];
        }
        /* Read in one year: the date says when, the status says that it was.
           Both, because a date alone is also on a book that was given up, and
           stays on one that has been taken up again - and that one is being
           read, not read. */
        if (($filters['read'] ?? '') !== '') {
            $conditions[] = "b.reading_status = 'read' AND b.finished_at BETWEEN ? AND ?";
            array_push($parameters, $filters['read'] . '-01-01', $filters['read'] . '-12-31');
        }
        if (($filters['language'] ?? '') !== '') {
            $conditions[] = 'b.language = ?';
            $parameters[] = $filters['language'];
        }
        if ((int) ($filters['rating'] ?? 0) > 0) {
            $conditions[] = 'b.rating >= ?';
            $parameters[] = (int) $filters['rating'];
        }
        // Everything by one person. Matched on the folded key rather than
        // the name, so "Flechsig, Dorothea" and "Dorothea Flechsig" - which
        // are one person in the database - stay one person in the URL too.
        if (($filters['author'] ?? '') !== '') {
            $conditions[] = 'EXISTS (SELECT 1 FROM book_authors ba3 JOIN authors a3 ON a3.id = ba3.author_id'
                . '            WHERE ba3.book_id = b.id AND a3.match_key = ?)';
            $parameters[] = Text::authorMatchKey((string) $filters['author']);
        }
        if (($filters['series'] ?? '') !== '') {
            $conditions[] = 'b.series_id = (SELECT id FROM series WHERE owner_id = ? AND slug = ?)';
            $parameters[] = $ownerId;
            $parameters[] = $filters['series'];
        }
        if (($filters['tag'] ?? '') !== '') {
            // A tag taken out of use stops being a filter too, or its address
            // would keep working long after it left every list.
            $join = 'JOIN book_tags bt ON bt.book_id = b.id JOIN tags t ON t.id = bt.tag_id';
            $conditions[] = 't.slug = ? AND t.dropped_at IS NULL';
            $parameters[] = $filters['tag'];
        }
        /* The gaps, as a filter.
         *
         * One parameter with a name for each gap rather than three yes/no
         * ones: nobody ever wants "books that do have an author", and the
         * dashboard's counts and these lists have to mean the same thing -
         * a number linking to a list that says something else is worse than
         * no link.
         *
         * "Unrated" means read and unrated. A book nobody has read yet is
         * not missing its rating; it is waiting.
         */
        $missing = $filters['missing'] ?? '';
        if ($missing === 'genre') {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM book_tags bt4 JOIN tags t4 ON t4.id = bt4.tag_id'
                . "            WHERE bt4.book_id = b.id AND t4.kind = 'genre' AND t4.dropped_at IS NULL)";
        } elseif ($missing === 'author') {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM book_authors ba4 WHERE ba4.book_id = b.id)';
        } elseif ($missing === 'rating') {
            $conditions[] = "b.rating IS NULL AND b.reading_status = 'read'";
        }

        // The hundred books with no ISBN are exactly the ones that cannot be
        // looked up automatically, so being able to list them is what makes
        // them findable at all.
        if (($filters['isbn'] ?? '') === 'yes') {
            $conditions[] = 'b.isbn13 IS NOT NULL';
        } elseif (($filters['isbn'] ?? '') === 'no') {
            $conditions[] = 'b.isbn13 IS NULL';
        }
        // Which books have been written about. The blog is the reason the
        // shelf exists, so "what have I already reviewed" and "what is still
        // waiting to be written up" are the two halves of a working queue.
        // An empty string counts as no review: the edit form stores NULL, but
        // an import or a hand-edited row need not have.
        if (($filters['review'] ?? '') === 'yes') {
            $conditions[] = "b.review_url IS NOT NULL AND b.review_url <> ''";
        } elseif (($filters['review'] ?? '') === 'no') {
            $conditions[] = "(b.review_url IS NULL OR b.review_url = '')";
        }
        // Covers arrive gradually, so "show me the ones that have one" and
        // "show me what still needs one" are both worth asking for.
        if (($filters['cover'] ?? '') === 'yes') {
            $conditions[] = 'EXISTS (SELECT 1 FROM covers c WHERE c.book_id = b.id AND c.rejected_at IS NULL)';
        } elseif (($filters['cover'] ?? '') === 'no') {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM covers c WHERE c.book_id = b.id AND c.rejected_at IS NULL)';
        }

        return [['sql' => implode(' AND ', $conditions), 'join' => $join], $parameters];
    }

    /** @return array{with: int, without: int} */
    /** How many books there are at all, filters aside. */
    /**
     * Every book of this owner by id, with just what identifies it.
     *
     * @return array<int, array{id: int, isbn13: ?string, title: string}>
     */
    public function identities(int $ownerId): array
    {
        $statement = $this->pdo->prepare('SELECT id, isbn13, title FROM books WHERE owner_id = ?');
        $statement->execute([$ownerId]);

        $books = [];
        foreach ($statement->fetchAll() as $book) {
            $books[(int) $book['id']] = $book;
        }

        return $books;
    }

    public function countAll(int $ownerId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM books WHERE owner_id = ?');
        $statement->execute([$ownerId]);

        return (int) $statement->fetchColumn();
    }

    public function countByIsbn(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                 SUM(CASE WHEN isbn13 IS NOT NULL THEN 1 ELSE 0 END) AS with_isbn,
                 SUM(CASE WHEN isbn13 IS NULL THEN 1 ELSE 0 END) AS without_isbn
               FROM books WHERE owner_id = ?'
        );
        $statement->execute([$ownerId]);
        $row = $statement->fetch() ?: [];

        return [
            'with'    => (int) ($row['with_isbn'] ?? 0),
            'without' => (int) ($row['without_isbn'] ?? 0),
        ];
    }

    /** @return array{with: int, without: int} */
    public function countByReview(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT
                 SUM(CASE WHEN review_url IS NOT NULL AND review_url <> '' THEN 1 ELSE 0 END) AS with_review,
                 SUM(CASE WHEN review_url IS NULL OR review_url = '' THEN 1 ELSE 0 END) AS without_review
               FROM books WHERE owner_id = ?"
        );
        $statement->execute([$ownerId]);
        $row = $statement->fetch() ?: [];

        return [
            'with'    => (int) ($row['with_review'] ?? 0),
            'without' => (int) ($row['without_review'] ?? 0),
        ];
    }

    /**
     * How few reading dates make "Zuletzt gelesen" a sort worth offering.
     *
     * The sort orders by the date a book was finished. Books without one land
     * together at the end, and on a shelf where almost nothing carries a date
     * that is the whole shelf: one book, then the alphabet. It looks broken,
     * and the reason it is not - "gelesen" the status and "zuletzt gelesen"
     * the date are different facts - is not something a sidebar can explain.
     *
     * Five rather than a share of the shelf. A share would take the sort away
     * from somebody who has just started dating their books, exactly while
     * they are watching the list grow; five is the point where there is an
     * order to look at, whether the shelf holds fifty books or three thousand.
     */
    public const MIN_READING_DATES = 5;

    /** Books with a finishing date, which is not the same as books read. */
    public function countDated(int $ownerId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(finished_at) FROM books WHERE owner_id = ?'
        );
        $statement->execute([$ownerId]);

        return (int) $statement->fetchColumn();
    }

    /** @return array{with: int, without: int} */
    public function countByCover(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                 SUM(CASE WHEN EXISTS (SELECT 1 FROM covers c WHERE c.book_id = b.id AND c.rejected_at IS NULL) THEN 1 ELSE 0 END) AS with_cover,
                 SUM(CASE WHEN EXISTS (SELECT 1 FROM covers c WHERE c.book_id = b.id AND c.rejected_at IS NULL) THEN 0 ELSE 1 END) AS without_cover
               FROM books b WHERE b.owner_id = ?'
        );
        $statement->execute([$ownerId]);
        $row = $statement->fetch() ?: [];

        return [
            'with'    => (int) ($row['with_cover'] ?? 0),
            'without' => (int) ($row['without_cover'] ?? 0),
        ];
    }

    /** @return array<string,int> */
    public function countBy(int $ownerId, string $column): array
    {
        $allowed = ['reading_status', 'binding', 'acquisition_type', 'rating', 'published_year', 'language'];
        if (!in_array($column, $allowed, true)) {
            throw new \InvalidArgumentException('Not a groupable column: ' . $column);
        }

        $statement = $this->pdo->prepare(
            "SELECT {$column} AS bucket, COUNT(*) AS n FROM books WHERE owner_id = ? GROUP BY {$column} ORDER BY n DESC"
        );
        $statement->execute([$ownerId]);

        $counts = [];
        foreach ($statement->fetchAll() as $row) {
            $counts[(string) ($row['bucket'] ?? '')] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * How many books reach each whole number of stars, counting upwards.
     *
     * Cumulative, because the filter is "ab vier Sternen" and not "genau
     * vier": four and a half is a book somebody liked more than four, and a
     * row that left it out would be the one row nobody expects to be missing.
     * The condition in buildWhere() is >= for the same reason.
     *
     * Summed in PHP rather than in SQL. Rounding a decimal down is where the
     * two dialects part company - SQLite has no FLOOR unless it was compiled
     * with one, and MySQL's CAST rounds 4.5 up to 5 rather than down to 4 -
     * so the halves would land in different rows depending on the database.
     *
     * @return array<int,int> 1 to 5 => how many books rate at least that
     */
    public function countByRating(int $ownerId): array
    {
        $exact = $this->countBy($ownerId, 'rating');

        $atLeast = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ($exact as $rating => $count) {
            if ($rating === '') {
                continue;
            }
            $step = (int) floor((float) $rating);
            for ($threshold = 1; $threshold <= min(5, $step); $threshold++) {
                $atLeast[$threshold] += $count;
            }
        }

        return $atLeast;
    }

    /**
     * The shelf in a few figures.
     *
     * The pages are those of the books marked as read, with or without a
     * date: shown as "pages read", they used to include the unread pile. When
     * a book was read long ago nobody can say any more, that it was they can.
     *
     * @return array<string,int|float|null>
     */
    public function totals(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*)               AS books,
                    SUM(CASE WHEN reading_status = 'read' THEN page_count END) AS pages,
                    SUM(price)             AS spend,
                    AVG(rating)            AS avg_rating,
                    COUNT(isbn13)          AS with_isbn,
                    COUNT(rating)          AS with_rating
               FROM books WHERE owner_id = ?"
        );
        $statement->execute([$ownerId]);

        /** @var array<string,int|float|null> */
        return $statement->fetch() ?: [];
    }

    /**
     * Books read per calendar year: finished then, and marked as read.
     *
     * The same two conditions as the shelf's "read" filter, which is where a
     * year's number leads. Reads the date column directly rather than using a
     * date function, because MySQL and SQLite spell those differently and the
     * format stored is a plain ISO date either way.
     *
     * @return array<int,int>
     */
    public function finishedPerYear(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT SUBSTR(finished_at, 1, 4) AS y, COUNT(*) AS n
               FROM books
              WHERE owner_id = ? AND reading_status = \'read\' AND finished_at IS NOT NULL
              GROUP BY y ORDER BY y ASC'
        );
        $statement->execute([$ownerId]);

        $years = [];
        foreach ($statement->fetchAll() as $row) {
            $years[(int) $row['y']] = (int) $row['n'];
        }

        return $years;
    }

    /**
     * One year of reading: the books, their pages, and how they fell into it.
     *
     * Through the shelf's own filter, so that the number here and the list it
     * links to cannot say different things.
     *
     * @return array{books: int, pages: int, months: array<int,int>} months 1 to 12, empty ones included
     */
    public function readIn(int $ownerId, int $year): array
    {
        [$where, $parameters] = $this->buildWhere($ownerId, ['read' => sprintf('%04d', $year)]);
        $statement = $this->pdo->prepare(
            "SELECT SUBSTR(b.finished_at, 6, 2) AS m, COUNT(*) AS n, SUM(b.page_count) AS pages
               FROM books b {$where['join']} WHERE {$where['sql']} GROUP BY m"
        );
        $statement->execute($parameters);

        $read = ['books' => 0, 'pages' => 0, 'months' => array_fill(1, 12, 0)];
        foreach ($statement->fetchAll() as $row) {
            $read['months'][(int) $row['m']] = (int) $row['n'];
            $read['books'] += (int) $row['n'];
            $read['pages'] += (int) $row['pages'];
        }

        return $read;
    }

    /** Books marked as read that do not say when, and so belong to no year. */
    public function countReadUndated(int $ownerId): int
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM books WHERE owner_id = ? AND reading_status = 'read' AND finished_at IS NULL"
        );
        $statement->execute([$ownerId]);

        return (int) $statement->fetchColumn();
    }

    /** How complete the catalogue is, field by field - the dashboard's to-do list. */
    public function fieldCoverage(int $ownerId): array
    {
        $fields = [
            'isbn13', 'subtitle', 'publisher', 'published_year', 'page_count',
            'language', 'binding', 'price', 'acquisition_type', 'acquired_at',
            'started_at', 'finished_at', 'rating', 'notes',
        ];
        $selects = ['COUNT(*) AS total'];
        foreach ($fields as $field) {
            $selects[] = sprintf('COUNT(%s) AS %s', $field, $field);
        }

        $statement = $this->pdo->prepare(
            'SELECT ' . implode(', ', $selects) . ' FROM books WHERE owner_id = ?'
        );
        $statement->execute([$ownerId]);

        return array_map('intval', $statement->fetch() ?: []);
    }

    /** Fields a tag may be folded into. Anything else is not a field. */
    public const FILLABLE_FROM_TAG = ['binding', 'language'];

    /**
     * Write a value into one field for a set of books, where it is still empty.
     *
     * For the tags that are really a field in disguise: "Taschenbücher" says
     * what binding says, and 90 of its 92 books already say paperback. The
     * two that say hardcover are not corrected - a shop category is not
     * better evidence than the record - they are counted and reported, so
     * somebody can look.
     *
     * @param  list<int> $bookIds
     * @param  bool      $dryRun count what would happen and write nothing
     * @return array{filled: int, already: int, conflicting: int}
     */
    public function fillFieldFor(
        int $ownerId,
        array $bookIds,
        string $field,
        string $value,
        bool $dryRun = false
    ): array
    {
        if (!in_array($field, self::FILLABLE_FROM_TAG, true)) {
            throw new \InvalidArgumentException('Not a fillable field: ' . $field);
        }
        if ($bookIds === []) {
            return ['filled' => 0, 'already' => 0, 'conflicting' => 0];
        }

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

        $read = $this->pdo->prepare(
            "SELECT id, $field AS value FROM books WHERE owner_id = ? AND id IN ($placeholders)"
        );
        $read->execute([$ownerId, ...$bookIds]);

        $empty = [];
        $already = 0;
        $conflicting = 0;
        foreach ($read->fetchAll() as $row) {
            $current = $row['value'];
            if ($current === null || $current === '') {
                $empty[] = (int) $row['id'];
            } elseif ((string) $current === $value) {
                $already++;
            } else {
                $conflicting++;
            }
        }

        if ($empty !== [] && !$dryRun) {
            $slots = implode(',', array_fill(0, count($empty), '?'));
            $write = $this->pdo->prepare(
                "UPDATE books SET $field = ? WHERE owner_id = ? AND id IN ($slots)"
            );
            $write->execute([$value, $ownerId, ...$empty]);
        }

        return ['filled' => count($empty), 'already' => $already, 'conflicting' => $conflicting];
    }

    /**
     * Everything the review matcher needs.
     *
     * Two queries and a loop rather than one query with GROUP_CONCAT: that
     * function takes its separator differently in MySQL and in SQLite, and
     * this project runs on both.
     *
     * @return list<array{id: int, isbn13: ?string, title: string, review_url: ?string, authors: list<string>}>
     */
    public function forReviewMatching(int $ownerId): array
    {
        $people = [];
        $names = $this->pdo->prepare(
            'SELECT ba.book_id, a.name
               FROM book_authors ba
               JOIN authors a ON a.id = ba.author_id
               JOIN books b ON b.id = ba.book_id
              WHERE b.owner_id = ?
           ORDER BY ba.position'
        );
        $names->execute([$ownerId]);
        foreach ($names->fetchAll() as $row) {
            $people[(int) $row['book_id']][] = (string) $row['name'];
        }

        $statement = $this->pdo->prepare(
            'SELECT id, isbn13, title, review_url FROM books WHERE owner_id = ?'
        );
        $statement->execute([$ownerId]);

        return array_map(
            static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'isbn13'     => $row['isbn13'],
                'title'      => (string) $row['title'],
                'review_url' => $row['review_url'],
                'authors'    => $people[(int) $row['id']] ?? [],
            ],
            $statement->fetchAll()
        );
    }

    /** @return int 1 when the row changed */
    public function setReviewUrl(int $ownerId, int $bookId, string $url): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE books SET review_url = ?, updated_at = ? WHERE id = ? AND owner_id = ?'
        );
        $statement->execute([$url, date('Y-m-d H:i:s'), $bookId, $ownerId]);

        return $statement->rowCount();
    }

    /**
     * Write an ISBN a book has been missing.
     *
     * Only ever into an empty field, and only the 13-digit form plus the 10
     * derived from it, so a book found through its review ends up looking
     * exactly like one found through a scanner.
     */
    public function setIsbnIfEmpty(int $ownerId, int $bookId, string $isbn13, ?string $isbn10): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE books SET isbn13 = ?, isbn10 = ?, updated_at = ?
              WHERE id = ? AND owner_id = ? AND (isbn13 IS NULL OR isbn13 = ?)'
        );
        $statement->execute([$isbn13, $isbn10, date('Y-m-d H:i:s'), $bookId, $ownerId, '']);

        return $statement->rowCount();
    }

    /**
     * Every book, one at a time, oldest first - for an export, which must
     * not hold three thousand rows and their covers in memory at once.
     *
     * @return iterable<array<string, mixed>>
     */
    public function eachForOwner(int $ownerId): iterable
    {
        $statement = $this->pdo->prepare('SELECT * FROM books WHERE owner_id = ? ORDER BY id ASC');
        $statement->execute([$ownerId]);

        while (($book = $statement->fetch()) !== false) {
            yield $book;
        }
    }

    /**
     * What a sitemap lists: every book's address and when it last changed.
     *
     * @return list<array{slug: string, updated_at: ?string}>
     */
    public function sitemapEntries(int $ownerId, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT slug, updated_at FROM books WHERE owner_id = ? ORDER BY id ASC LIMIT ' . max(1, $limit)
        );
        $statement->execute([$ownerId]);

        return $statement->fetchAll();
    }
}
