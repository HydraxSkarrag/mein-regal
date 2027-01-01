<?php
declare(strict_types=1);

namespace App\Controller;

use App\Content\TagField;
use App\Core\CoverStorage;
use App\Core\ErrorLog;
use App\Core\Formatter;
use App\Core\Input;
use App\Core\Isbn;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Http\Application;
use App\Lookup\CoverFinder;
use App\Lookup\CoverPreviews;
use App\Lookup\HttpClient;
use App\Lookup\LookupChain;
use App\Lookup\TitleSearch;
use App\Repository\CoverRepository;
use Throwable;

/**
 * Editing a book.
 *
 * The dashboard reports how complete the records are, and that figure is only
 * useful if it can be acted on - a page that tells you 6% of your books name
 * a publisher, with no way to add one, is a complaint rather than a tool.
 *
 * Every field the import touched can be corrected here, including the ones
 * the metadata sources cannot supply: what the book cost, where it came from,
 * and whether the blog has a review of it.
 */
final class BookController
{
    private const STATUSES  = ['read', 'unread', 'abandoned', 'reading'];
    private const BINDINGS  = ['hardcover', 'paperback', 'ebook', 'audiobook'];

    /** The two worth offering unprompted; the rest come from the shelf itself. */
    private const LANGUAGES = ['ger', 'eng'];
    private const ACQUIRED  = ['purchase', 'review_copy', 'gift', 'prize', 'loan', 'swap'];
    private const ROLES     = ['author', 'illustrator', 'translator', 'editor', 'narrator'];

    public function __construct(private readonly Application $app)
    {
    }

    /**
     * A book by hand, for the ones no catalogue has.
     *
     * Nothing in the application could make a book without an ISBN. The
     * scanner needs one by definition and its save refuses anything else, so
     * a shelf's Fontane in five volumes and its picture book from 1988 could
     * only ever arrive through a CSV import - 82 of them did, and there was
     * no way to add the 83rd.
     *
     * A title and nothing else. Everything a book can carry is already on the
     * edit page, with its validation, its contributors and its tags, so this
     * asks for the one field a book cannot do without and then hands over.
     * Writing a second full form would be writing a second place for every
     * later field to be forgotten.
     */
    public function blank(Request $request): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $error = null;
        $found = null;
        $previews = [];

        /* The book the last submission dealt with, named in the address so a
           reload cannot make a second one. Searching, picking and searching
           again is the whole point of this page - landing on the edit form
           after every pick ended the run, the same dead end the scanner had
           on its other two doors. What was just put away stays on screen as
           a line and a link, and the fields are empty for the next title. */
        $justAdded = null;
        $slug = trim($request->query('book'));
        if ($slug !== '') {
            $justAdded = $this->app->books->findBySlug($this->app->ownerId, $slug);
        }

        $title = $request->isPost() ? trim($request->post('title')) : '';
        $author = $request->isPost() ? trim($request->post('author')) : '';

        if ($request->isPost() && !$this->app->csrf->isValid($request->allPost())) {
            /* Asked here, once, for both buttons and for a picked record. The
               form always sent its token and nothing ever looked at it. What
               was typed stays in the fields, so sending it again is one
               press. */
            $error = t('error.csrf');
        } elseif ($request->isPost() && $request->post('action') === 'search') {
            /* Ask the catalogue; create nothing. What comes back is a
               shortlist to choose from - see App\Lookup\TitleSearch for why
               the German National Library and nobody else. */
            try {
                $found = (new TitleSearch(new HttpClient($this->app->config->str('api_contact'))))
                    ->find($title, $author);
                if ($found === []) {
                    $error = t('new.search.nothing');
                } else {
                    /* The pictures, fetched here rather than by the browser.
                       The catalogue puts a bot check in front of a browser's
                       first request, so a page loading them itself gets HTML
                       where it wanted a cover - and gets it or not depending
                       on whether that browser has been to the DNB before.
                       Ten at once, which measured at three tenths of a second
                       and forty kilobytes for the lot. */
                    $previews = (new CoverPreviews($this->app->config->str('api_contact')))
                        ->forIsbns(array_filter(array_column($found, 'isbn13')));
                }
            } catch (Throwable $e) {
                error_log('[regal] title search failed: ' . $e->getMessage());
                $error = t('new.search.failed');
            }
        } elseif ($request->isPost()) {
            if ($title === '') {
                $error = t('new.title.required');
            } else {
                return $this->createByHand($request, $title);
            }
        }

        return Response::html($this->app->view->render('layout.base', [
            'content'   => $this->app->view->render('shelf.new', [
                'error'     => $error,
                'title'     => $title,
                'author'    => $author,
                'found'     => $found,
                'previews'  => $previews,
                'justAdded' => $justAdded,
                'csrfField' => $this->app->csrf->field(),
            ]),
            'title'     => t('new.title'),
            'current'   => 'scan',
            'noIndex'   => true,
        ]));
    }

    /**
     * Make the book, then go to the page that finishes it.
     *
     * Everything a picked record gave is carried over in hidden fields, so a
     * chosen catalogue entry arrives complete and a bare title arrives as a
     * title. Either way the next screen is the ordinary edit page, which is
     * the one place that knows how to fill a book in.
     */
    private function createByHand(Request $request, string $title): Response
    {
        $isbn13 = Isbn::normalize($request->post('isbn13'));

        /* Which of the two buttons this was. A record picked out of the
           catalogue arrives complete, so there is nothing to fill in and the
           next thing wanted is the next book; a bare title arrives as a bare
           title, and the edit page is the only place that can finish it.
           
           The form says which rather than this guessing from the fields:
           a catalogue record with no ISBN and no publisher looks exactly like
           a typed one, and there are plenty of those. */
        $fromSearch = $request->post('from') === 'search';

        /* An ISBN already on the shelf means the book is too, and the
           catalogue has just handed back its record. Saying so beats making a
           second copy that the scanner would then find first. */
        if ($isbn13 !== null) {
            $existing = $this->app->books->findByIsbn($this->app->ownerId, $isbn13);
            if ($existing !== null) {
                if ($fromSearch) {
                    $this->app->session->flash(t('scan.duplicate'), 'error');

                    return Response::redirect('/book/new?book=' . rawurlencode($existing['slug']));
                }

                return Response::redirect('/book/' . $existing['slug'] . '/edit');
            }
        }

        $bookId = $this->app->books->insert($this->app->ownerId, [
            'isbn13'         => $isbn13,
            'isbn10'         => $isbn13 !== null ? Isbn::to10($isbn13) : null,
            'title'          => mb_substr($title, 0, 500),
            'publisher'      => Input::text($request->post('publisher'), 255),
            'published_year' => Input::int($request->post('published_year'), 1400, 2100),
            'page_count'     => Input::int($request->post('page_count'), 1, 30000),
            'language'       => Input::oneOf($request->post('language'), self::LANGUAGES),
            'reading_status' => 'unread',
        ]);

        /* Names arrive pipe-separated because they came from a list this page
           rendered, not from a form somebody filled in row by row.
           
           Falling back to the search field is the point: somebody who typed a
           title and an author and then chose "create without searching" has
           already named the author, and asking again on the next page for
           something they just typed is the sort of thing that makes a form
           feel like it was not listening. */
        $names = trim($request->post('authors')) !== ''
            ? $request->post('authors')
            : $request->post('author');

        $people = [];
        foreach (array_slice(explode('|', $names), 0, 20) as $raw) {
            $name = Text::tidyName($raw);
            if ($name !== '' && !Text::isPlaceholderName($name)) {
                $people[] = ['name' => $name, 'role' => 'author'];
            }
        }
        if ($people !== []) {
            $this->app->books->replaceAuthors($this->app->ownerId, $bookId, $people, $this->app->authors);
        }

        /* One try at a cover while an ISBN is in hand, through the services
           that answer by ISBN alone - no quota, one request. It saves the
           trip to the edit page's own button, which is the next thing anybody
           would press. */
        if ($isbn13 !== null) {
            try {
                (new CoverFinder(
                    $this->app->lookup,
                    $this->app->covers,
                    new CoverStorage(PROJECT_ROOT . '/public/covers')
                ))->fromServices($bookId, $isbn13);
            } catch (Throwable $e) {
                error_log('[regal] cover after adding by hand failed: ' . $e->getMessage());
            }
        }

        $book = $this->app->books->findById($this->app->ownerId, $bookId);

        if ($fromSearch) {
            $this->app->session->flash(t('scan.saved', ['title' => $book['title'] ?? $title]), 'ok');

            return Response::redirect('/book/new?book=' . rawurlencode((string) ($book['slug'] ?? '')));
        }

        return Response::redirect('/book/' . ($book['slug'] ?? '') . '/edit');
    }

    public function form(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }

        return $this->render($book);
    }

    public function save(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            /* An upload larger than post_max_size makes PHP discard the whole
               body, token included. Saying "the form went stale" would send
               someone to try the same oversized picture again. */
            $tooBig = $request->allPost() === []
                && ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;

            return $this->render($book, $tooBig ? t('edit.cover.toolarge') : t('error.csrf'), $request);
        }

        $title = trim($request->post('title'));
        if ($title === '') {
            return $this->render($book, t('edit.title.required'), $request);
        }

        $bookId = (int) $book['id'];

        /* The ISBN is editable because the hundred books that have none are
           exactly the ones that need it most: without it there is nothing to
           look a cover up by, and nothing to ask the DNB about. */
        $rawIsbn = trim($request->post('isbn13'));
        $isbn13 = null;
        if ($rawIsbn !== '') {
            $isbn13 = Isbn::normalize($rawIsbn);
            if ($isbn13 === null) {
                /* A product barcode has a perfectly good check digit - it is
                   simply not a book. Telling someone their check digit is
                   wrong sends them hunting for a typo that is not there. */
                $digits = preg_replace('/\D/', '', $rawIsbn) ?? '';
                $message = strlen($digits) === 13 && Isbn::hasValidEan13Checksum($digits)
                    ? t('edit.isbn.notabook')
                    : t('edit.isbn.invalid');

                return $this->render($book, $message, $request);
            }
            // Two books claiming the same ISBN makes the duplicate check
            // during scanning point at whichever the database returns first.
            $existing = $this->app->books->findByIsbn($this->app->ownerId, $isbn13);
            if ($existing !== null && (int) $existing['id'] !== $bookId) {
                return $this->render($book, t('edit.isbn.taken', ['title' => $existing['title']]), $request);
            }
        }

        $seriesId = $this->app->series->findOrCreate(
            $this->app->ownerId,
            $request->post('series')
        );
        $volume = Input::volumeSpan($request->post('series_index'));

        try {
            $this->app->pdo->beginTransaction();

            $this->app->books->update($this->app->ownerId, $bookId, [
                'isbn13'           => $isbn13,
                'isbn10'           => $isbn13 !== null ? Isbn::to10($isbn13) : null,
                'title'            => mb_substr($title, 0, 500),
                'subtitle'         => Input::text($request->post('subtitle'), 500),
                'publisher'        => Input::text($request->post('publisher'), 255),
                'published_year'   => Input::int($request->post('published_year'), 1400, 2100),
                'page_count'       => Input::int($request->post('page_count'), 1, 30000),
                'language'         => Input::oneOf(
                    $request->post('language'),
                    $this->languageOptions($book['language'] ?? null)
                ),
                'binding'          => Input::oneOf($request->post('binding'), self::BINDINGS),
                'price'            => Input::price($request->post('price')),
                'acquisition_type' => Input::oneOf($request->post('acquisition_type'), self::ACQUIRED),
                'acquired_at'      => Input::date($request->post('acquired_at')),
                'reading_status'   => Input::oneOf($request->post('reading_status'), self::STATUSES) ?? 'unread',
                'started_at'       => Input::date($request->post('started_at')),
                'finished_at'      => Input::date($request->post('finished_at')),
                'rating'           => Input::rating($request->post('rating')),
                'notes'            => Input::text($request->post('notes'), 65535),
                'review_url'       => Input::url($request->post('review_url')),
                /* The name is turned into a series here rather than in the
                   repository, because "make one if it is not there" is a
                   decision about the shelf and the repository writes rows.
                   An empty field takes the book out of its series and leaves
                   the series standing - it may still have other volumes. */
                'series_id'        => $seriesId,
                /* One field for both numbers. A Sammelband is typed the way
                   it is written on the spine - "5-6" - rather than needing a
                   second box that stays empty for every other book. */
                'series_index'     => $seriesId === null ? null : $volume[0],
                'series_index_end' => $seriesId === null ? null : $volume[1],
            ]);

            $this->app->books->replaceAuthors(
                $this->app->ownerId,
                $bookId,
                $this->parseContributors($request),
                $this->app->authors
            );

            /* Said after the save rather than refused before it: the rest of
               the form is fine, and a removed name is the one thing in it the
               shelf will not take. Without a script this is the only place it
               is said; with one, the field has said it already. */
            $refusedTags = $this->app->tags->refusedAmong($this->app->ownerId, $this->parseTags($request->post('tags')));

            $this->app->books->replaceTags(
                $this->app->ownerId,
                $bookId,
                $this->parseTags($request->post('tags')),
                $this->app->tags,
                /* Which of the new ones the user asked to be genres. Empty
                   without JavaScript, and that is the right fallback: a tag
                   nobody classified is a label, which is what the whole shelf
                   defaults to. */
                $this->parseTags($request->post('new_genres'))
            );

            $this->app->pdo->commit();
        } catch (Throwable $e) {
            if ($this->app->pdo->inTransaction()) {
                $this->app->pdo->rollBack();
            }
            ErrorLog::record($e, 'saving an edited book');

            return $this->render($book, t('error.500.title'), $request);
        }

        /* A cover uploaded alongside the edit. Handled after the commit so a
           bad image cannot undo a good edit.
           
           Every outcome except "no file was chosen" has to say something.
           Skipping quietly on an error code is how a three-megabyte photo
           came to vanish without a word: PHP rejects it before any of this
           runs, and the page then reported a successful save. */
        $upload = null;
        $uploadError = UPLOAD_ERR_NO_FILE;
        // Two ways to hand over one picture: the camera, or one already taken.
        foreach (['cover_photo', 'cover'] as $field) {
            $given = $request->file($field);
            $givenError = (int) ($given['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($given !== null && $givenError !== UPLOAD_ERR_NO_FILE) {
                $upload = $given;
                $uploadError = $givenError;
                break;
            }
        }

        if ($uploadError === UPLOAD_ERR_OK) {
            $this->storeCover($bookId, $upload, (string) ($book['isbn13'] ?? $book['slug']));
        } elseif ($uploadError !== UPLOAD_ERR_NO_FILE) {
            $this->app->session->flash($this->uploadMessage($uploadError), 'error');
        }

        $this->app->session->flash(t('edit.saved'), 'ok');
        if ($refusedTags !== []) {
            $this->app->session->flash(t('edit.tags.refused', [
                'names' => implode(', ', array_map(static fn (string $n): string => t('edit.tags.quoted', ['name' => $n]), $refusedTags)),
            ]), 'hint');
        }

        /* Read back rather than reused: $book is the row as it was before the
           save, and correcting a title now moves the book to a new address.
           Redirecting to the one we arrived on would land on a 404 - the last
           thing anybody expects from a successful save. */
        $saved = $this->app->books->findById($this->app->ownerId, $bookId);

        return Response::redirect('/book/' . ($saved['slug'] ?? $book['slug']));
    }

    /**
     * Give a book away.
     *
     * POST only and behind a CSRF token, because a link that deletes on GET
     * is one prefetching browser away from an empty shelf. The typed
     * confirmation is not ceremony either: without it the delete button sits
     * a mis-tap away from Save on a phone.
     */
    public function delete(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return $this->render($book, t('error.csrf'));
        }
        $confirm = mb_strtoupper(trim($request->post('confirm')), 'UTF-8');
        if (!in_array($confirm, ['LOESCHEN', 'LÖSCHEN', 'DELETE'], true)) {
            return $this->render($book, t('delete.confirm.missing'));
        }

        $title = (string) $book['title'];

        try {
            $this->app->pdo->beginTransaction();
            $result = $this->app->books->delete($this->app->ownerId, (int) $book['id']);
            $this->app->pdo->commit();
        } catch (Throwable $e) {
            if ($this->app->pdo->inTransaction()) {
                $this->app->pdo->rollBack();
            }
            ErrorLog::record($e, 'deleting a book');

            return $this->render($book, t('error.500.title'));
        }

        // Files go only after the rows are safely gone, so a failure here
        // leaves an orphaned image rather than a book pointing at nothing.
        if ($result['deleted']) {
            $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
            foreach ($result['coverPaths'] as $path) {
                $storage->delete($path);
            }
        }

        $this->app->session->flash(t('delete.done', ['title' => $title]), 'ok');

        return Response::redirect('/');
    }

    /**
     * Throw a cover away.
     *
     * Wanted more often than it sounds: a cover fetched from elsewhere can be
     * the wrong edition, and a photograph can simply be a bad one. Without
     * this the only way back is to delete the book.
     */
    public function deleteCover(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return $this->render($book, t('error.csrf'));
        }

        $paths = $this->app->covers->remove((int) $book['id']);

        $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
        foreach ($paths as $path) {
            $storage->delete($path);
        }

        $this->app->session->flash(t('cover.removed'), 'ok');

        return Response::redirect('/book/' . $book['slug'] . '/edit');
    }

    /** Which query parameters may travel back with a status change. */
    private const SHELF_QUERY = [
        'q', 'status', 'tag', 'series', 'author', 'language', 'rating',
        'review', 'cover', 'isbn', 'missing', 'read', 'sort', 'dir', 'page',
    ];

    /**
     * Read or unread, from the shelf, without opening the book.
     *
     * The scanner carries one switch for a whole run, and it lives on the
     * screen you leave before you start scanning - so a run put away under
     * the wrong one is not a slip, it is the arrangement. Repairing it meant
     * opening each book, its edit form, a dropdown and a save: four steps for
     * one field, twenty times over.
     *
     * From a tile it is one press. The shelf can already be narrowed to
     * exactly the books in question - sorted by when they were catalogued,
     * filtered by the status they wrongly carry - so the repair is a screen
     * of tiles and a run of clicks.
     *
     * The button names what it will do rather than what the book is, which is
     * what lets a book that is being read now, or was abandoned, keep an
     * honest control: it offers "als gelesen" and does exactly that.
     */
    public function setStatus(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }

        $back = self::shelfUrl($request->post('back'));

        if (!$this->app->csrf->isValid($request->allPost())) {
            return $request->wantsJson()
                ? Response::json(['error' => t('error.csrf')], 400)
                : Response::redirect($back);
        }

        $status = Input::oneOf($request->post('status'), self::STATUSES);
        if ($status === null) {
            return $request->wantsJson()
                ? Response::json(['error' => t('error.404.title')], 422)
                : Response::redirect($back);
        }

        $this->app->books->update(
            $this->app->ownerId,
            (int) $book['id'],
            ['reading_status' => $status] + self::finishedWith($book, $status, new \DateTimeImmutable())
        );

        if ($request->wantsJson()) {
            return Response::json(['status' => $status]);
        }

        return Response::redirect($back);
    }

    /**
     * What a tile press says about the day the book was finished.
     *
     * Pressing "als gelesen" on a book that has been standing there unread is
     * what somebody does when they close it, so today goes in as the date -
     * without one the book never shows up under "Zuletzt gelesen". A date that
     * is already there is the better answer and stays.
     *
     * A book entered within the last day is the other use of the button: a
     * scanning run put away under the wrong status. Those were read years ago
     * as likely as not, and a whole pile dated today would be a year in the
     * statistics that never happened. They get the status alone.
     *
     * The way back takes only today's date with it, so a press by mistake
     * leaves nothing behind and an older date survives.
     *
     * @param  array<string,mixed> $book
     * @return array{finished_at?: ?string}
     */
    private static function finishedWith(array $book, string $status, \DateTimeImmutable $now): array
    {
        $today = $now->format('Y-m-d');
        $finished = substr((string) ($book['finished_at'] ?? ''), 0, 10);

        if ($status !== 'read') {
            return $finished === $today ? ['finished_at' => null] : [];
        }

        $entered = strtotime((string) ($book['created_at'] ?? ''));
        $justEntered = $entered !== false && $entered > $now->getTimestamp() - 86400;

        return $finished === '' && !$justEntered && ($book['reading_status'] ?? '') !== 'read'
            ? ['finished_at' => $today]
            : [];
    }

    /**
     * Where a tile press returns to, rebuilt rather than followed.
     *
     * The address arrives in the form, because only the page knows which
     * filters and which page number the reader is standing on, and landing
     * back on an unfiltered shelf after every press would undo the point.
     * What arrives is a query string and never a path: it is taken apart,
     * the parameters the shelf actually has are kept, and the rest is
     * dropped. A return address off a form is otherwise somebody else's
     * redirect.
     */
    private static function shelfUrl(string $back): string
    {
        parse_str(ltrim(trim($back), '?'), $given);
        $kept = [];
        foreach (self::SHELF_QUERY as $key) {
            $value = $given[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $kept[$key] = $value;
            }
        }

        return $kept === [] ? '/' : '/?' . http_build_query($kept);
    }

    /**
     * Go and look for a cover for this one book.
     *
     * The nightly job works through the backlog on its own, but for a book
     * in front of you right now, waiting until tomorrow is silly.
     *
     * Two things about how it answers, both of them the same complaint:
     * pressing this used to leave the page. Inside the edit form that meant
     * everything typed and not yet saved was gone - a button that goes and
     * fetches a picture has no business discarding a paragraph of notes. So
     * it answers JSON when the page asks with fetch, and the block with the
     * cover in it is swapped where it stands. Without scripting the form
     * still posts and still redirects, exactly as before.
     *
     * And it now comes back to where it was pressed. The button also sits on
     * the book page, where a missing cover is what you actually notice, and
     * being dropped into the edit form afterwards is not an answer either.
     * Two fixed addresses rather than one posted along, because a return
     * address off a form is somebody else's redirect.
     */
    public function findCover(Request $request, array $params): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $book = $this->app->books->findBySlug($this->app->ownerId, $params['slug'] ?? '');
        if ($book === null) {
            return $this->app->notFound();
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return $request->wantsJson()
                ? Response::json(['found' => false, 'message' => t('error.csrf')], 400)
                : $this->render($book, t('error.csrf'));
        }

        $back = '/book/' . $book['slug'] . ($request->post('from') === 'book' ? '' : '/edit');

        $answer = function (bool $found, string $message, string $type) use ($request, $book, $back): Response {
            if ($request->wantsJson()) {
                return Response::json([
                    'found'   => $found,
                    'message' => $message,
                    /* The block as this page draws it, rendered once, here.
                       Handing back a URL instead would mean a second copy of
                       the markup in JavaScript, and the two would drift. */
                    'block'   => $found ? $this->app->view->render('partials.cover_current', [
                        'book'  => $book,
                        'cover' => $this->app->covers->bestFor((int) $book['id'], true),
                        'view'  => $this->app->view,
                    ]) : '',
                ]);
            }

            $this->app->session->flash($message, $type);

            return Response::redirect($back);
        };

        $isbn = $book['isbn13'] ?? null;
        if ($isbn === null) {
            return $answer(false, t('cover.search.no.isbn'), 'error');
        }

        /* What is on the page right now, so that pressing this button changes
           it.
           
           Provenance decides which of several covers a book shows, and an own
           photograph outranks everything - rightly, for the nightly job,
           which must never quietly paint over a picture of the actual copy.
           But it made this button do nothing visible: it said "Cover gefunden
           und gespeichert" and the page came back showing the same photograph
           as before, because the found one had been filed behind it.
           
           A button pressed by the owner, on this book, right now, is not the
           nightly job. It replaces what is showing. */
        $before = $this->app->covers->bestFor((int) $book['id'], true);

        $finder = new CoverFinder(
            $this->app->lookup,
            $this->app->covers,
            new CoverStorage(PROJECT_ROOT . '/public/covers')
        );
        $result = $finder->findFor((int) $book['id'], (string) $isbn);

        if ($result['stored']) {
            if ($before !== null && $before['source'] !== $result['source']) {
                $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
                foreach ($this->app->covers->remove((int) $book['id'], $before['source']) as $path) {
                    $storage->delete($path);
                }
            }

            return $answer(
                true,
                t('cover.search.found') . ' ' . t('cover.from.' . $result['source']),
                'ok'
            );
        }

        // "No cover found" is only true when every source was actually asked.
        return $answer(false, match (LookupChain::verdict($result['failures'])) {
            'quota'       => t('cover.search.quota'),
            'unreachable' => t('cover.search.unreachable'),
            default       => t('cover.search.none'),
        }, 'error');
    }

    /**
     * Which languages the dropdown may offer.
     *
     * It used to offer German and English and nothing else, while the DNB
     * hands out chi, fre, gmh, mul and zxx as readily as ger. A book in one
     * of those had no matching option, so the browser showed the empty one -
     * and saving the form, without anyone touching that field, wiped the
     * language. A list that cannot show a value must not be allowed to
     * decide it, so whatever the book carries is always among the options.
     *
     * @return list<string>
     */
    private function languageOptions(?string $current): array
    {
        $codes = self::LANGUAGES;
        foreach (array_keys($this->app->books->countBy($this->app->ownerId, 'language')) as $code) {
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = (string) $code;
            }
        }
        if ($current !== null && $current !== '' && !in_array($current, $codes, true)) {
            $codes[] = $current;
        }

        return $codes;
    }

    /** Why the file did not arrive, in words the person can act on. */
    private function uploadMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => t('edit.cover.toolarge'),
            UPLOAD_ERR_PARTIAL                        => t('edit.cover.partial'),
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION
                                                      => t('edit.cover.failed'),
            default                                   => t('edit.cover.failed'),
        };
    }

    private function storeCover(int $bookId, array $upload, string $key): void
    {
        try {
            $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
            $stored = $storage->storeUpload($upload, $key . '-own');
            $this->app->covers->save(
                $bookId,
                CoverRepository::SOURCE_OWN,
                $stored['path'],
                null,
                null,
                $stored['width'],
                $stored['height']
            );
        } catch (Throwable $e) {
            ErrorLog::record($e, 'storing a cover chosen in the edit form');
            $this->app->session->flash(
                $e->getMessage() === 'too_large'
                    ? t('edit.cover.toolarge')
                    : t('edit.cover.failed'),
                'error'
            );
        }
    }

    /**
     * The form, as the book is - or, after a save that was turned down, as it
     * was sent.
     *
     * A mistyped ISBN used to bring back the stored book, and with it the
     * notes as they were before the last half hour. The message said what was
     * wrong with one field and the page had quietly undone all the others.
     *
     * @param ?Request $sent the rejected submission, whose fields win
     */
    private function render(array $book, string $error = '', ?Request $sent = null): Response
    {
        $bookId = (int) $book['id'];
        $title = (string) $book['title'];

        $contributors = $this->app->authors->contributorsOf($this->app->ownerId, [$bookId])[$bookId] ?? [];

        /* The name rather than the id, because that is what the field shows
           and what the form posts back. A book whose series was deleted while
           this page was open simply comes back with an empty field. */
        $series = isset($book['series_id'])
            ? $this->app->series->find($this->app->ownerId, (int) $book['series_id'])
            : null;
        $book['series_name'] = $series['name'] ?? '';

        $fields = [
            /* Trailing ",0" is what the column stores and not what anybody
               types: 4.5 keeps its half, 12 does not become "12,0". A
               Sammelband comes back as "5-6", which is what was typed and
               what volumeSpan reads again. */
            'seriesIndex'   => Formatter::volume($book['series_index'], $book['series_index_end'] ?? null),
            'tagList'       => TagField::format(array_column($this->app->tags->forBook($this->app->ownerId, $bookId), 'name')),
            'newGenres'     => '',
            'isbnFormatted' => $book['isbn13'] !== null ? Isbn::format((string) $book['isbn13']) : '',
        ];
        // Nothing arrived at all when an upload was larger than PHP accepts;
        // then the stored book is the best there is.
        if ($sent !== null && $sent->allPost() !== []) {
            foreach (self::TYPED as $column) {
                $book[$column] = $sent->post($column);
            }
            $book['language'] = $book['language'] ?: null;
            $book['rating'] = Input::rating($sent->post('rating'));
            $book['series_name'] = $sent->post('series');
            $contributors = self::typedContributors($sent);
            $fields = [
                'seriesIndex'   => $sent->post('series_index'),
                'tagList'       => $sent->post('tags'),
                'newGenres'     => $sent->post('new_genres'),
                /* Beside the book rather than in it: whether the page offers
                   to look for a cover depends on the ISBN that is stored. */
                'isbnFormatted' => $sent->post('isbn13'),
            ];
        }

        $body = $this->app->view->render('shelf.edit', [
            'book'         => $book,
            'contributors' => $contributors,
            'knownSeries'  => $this->app->series->listForOwner($this->app->ownerId),
            ...$fields,
            'knownTags'    => $this->app->tags->allForOwner($this->app->ownerId),
            'removedTags'  => array_map(
                static fn (array $tag): array => ['name' => $tag['name'], 'into' => $tag['into']],
                $this->app->tags->removedNames($this->app->ownerId)
            ),
            'cover'        => $this->app->covers->bestFor($bookId, true),
            'statuses'     => self::STATUSES,
            'bindings'     => self::BINDINGS,
            'languages'    => $this->languageOptions($book['language'] ?? null),
            'acquired'     => self::ACQUIRED,
            'roles'        => self::ROLES,
            'error'        => $error,
            'csrfField'    => $this->app->csrf->field(),
            'view'         => $this->app->view,
        ]);

        return Response::html($this->app->view->render('layout.base', [
            'content' => $body,
            'title'   => t('book.edit') . ' – ' . $title,
            'current' => 'shelf',
            'noIndex' => true,
            'scripts' => ['/js/tags.js', '/js/series.js', '/js/edit.js'],
        ]), $error === '' ? 200 : 422)->noIndex();
    }

    /** The columns the form shows as they are, and can show again as sent. */
    private const TYPED = [
        'title', 'subtitle', 'publisher', 'published_year', 'page_count',
        'language', 'binding', 'price', 'acquisition_type', 'acquired_at',
        'reading_status', 'started_at', 'finished_at', 'notes', 'review_url',
    ];

    /**
     * The rows as they were typed, nothing tidied: this is what goes back
     * into the form, not what goes onto the shelf.
     *
     * @return list<array{name: string, role: string}>
     */
    private static function typedContributors(Request $sent): array
    {
        $post = $sent->allPost();
        $names = is_array($post['author_name'] ?? null) ? $post['author_name'] : [];
        $roles = is_array($post['author_role'] ?? null) ? $post['author_role'] : [];

        $rows = [];
        foreach (array_slice($names, 0, 20, true) as $index => $name) {
            if (is_string($name) && trim($name) !== '') {
                $rows[] = ['name' => $name, 'role' => is_string($roles[$index] ?? null) ? $roles[$index] : 'author'];
            }
        }

        return $rows;
    }

    /**
     * Contributors come in as two parallel lists, so a name keeps its role.
     *
     * @return list<array{name: string, role: string}>
     */
    private function parseContributors(Request $request): array
    {
        $post = $request->allPost();
        $names = is_array($post['author_name'] ?? null) ? $post['author_name'] : [];
        $roles = is_array($post['author_role'] ?? null) ? $post['author_role'] : [];

        $people = [];
        $seen = [];
        foreach (array_slice($names, 0, 20) as $index => $raw) {
            $name = Text::tidyName((string) $raw);
            if ($name === '' || Text::isPlaceholderName($name)) {
                continue;
            }
            $key = Text::authorMatchKey($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $role = (string) ($roles[$index] ?? 'author');
            $people[] = [
                'name' => mb_substr($name, 0, 255),
                'role' => in_array($role, self::ROLES, true) ? $role : 'author',
            ];
        }

        return $people;
    }

    /** @return list<string> */
    private function parseTags(string $raw): array
    {
        $tags = [];
        foreach (TagField::parse($raw) as $name) {
            $tags[] = mb_substr($name, 0, 190);
            if (count($tags) >= 12) {
                break;
            }
        }

        return array_values(array_unique($tags));
    }
}
