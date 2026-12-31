<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\CoverStorage;
use App\Core\ErrorLog;
use App\Core\Input;
use App\Core\Isbn;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Http\Application;
use App\Lookup\CoverFinder;
use App\Lookup\CoverPreviews;
use App\Lookup\DnbLookup;
use App\Lookup\HttpClient;
use App\Lookup\LookupChain;
use App\Repository\CoverRepository;
use Throwable;

/**
 * Scanning a barcode and putting the book on the shelf.
 *
 * The lookup endpoint is throttled per address. Without that, this server
 * becomes a free proxy to the DNB and to Google Books - on our address and
 * against our daily quota.
 */
final class ScanController
{
    private const LOOKUPS_PER_MINUTE = 20;

    public function __construct(private readonly Application $app)
    {
    }

    public function page(): Response
    {
        $guard = $this->app->requireSignIn();
        if ($guard !== null) {
            return $guard;
        }

        $body = $this->app->view->render('scan.index', [
            'csrfField' => $this->app->csrf->field(),
        ]);

        return Response::html($this->app->view->render('layout.base', [
            'content' => $body,
            'title'   => t('scan.title'),
            'current' => 'scan',
            'noIndex' => true,
            'narrow'  => true,
            'scripts' => ['/js/scanner.js'],
        ]))->noIndex();
    }

    /** POST /api/lookup - what do we know about this ISBN? */
    public function lookup(Request $request): Response
    {
        $guard = $this->requireSignedInJson();
        if ($guard !== null) {
            return $guard;
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return Response::json(['error' => t('error.csrf')], 400);
        }
        if (!$this->withinRateLimit($request->ip())) {
            return Response::json(['error' => 'rate_limited'], 429);
        }

        $isbn = Isbn::normalize($request->post('isbn'));
        if ($isbn === null) {
            $raw = preg_replace('/\D/', '', $request->post('isbn')) ?? '';

            return Response::json([
                'error' => strlen($raw) === 13
                    ? t('scan.not.a.book', ['code' => $raw])
                    : t('scan.invalid.isbn', ['code' => trim((string) $request->post('isbn'))]),
            ], 422);
        }

        // Already on the shelf? Say so before spending a request on it.
        $existing = $this->app->books->findByIsbn($this->app->ownerId, $isbn);
        if ($existing !== null) {
            return Response::json([
                'duplicate' => true,
                'message'   => t('scan.duplicate'),
                'book'      => ['title' => $existing['title'], 'slug' => $existing['slug']],
            ]);
        }

        $outcome = $this->app->lookup->find($isbn);
        $found = $outcome['result'];

        if ($found === null) {
            return Response::json([
                'found'   => false,
                'isbn'    => $isbn,
                /* With the number in it. Every one of these ends with
                   "von Hand erfassen", and the ISBN is the first thing the
                   form then wants back - reading it off the message beats
                   fetching the book again. It also settles, in a screenshot,
                   which number was actually asked about. */
                'message' => match (LookupChain::verdict($outcome['failures'])) {
                    'quota'       => t('scan.quota', ['isbn' => Isbn::format($isbn)]),
                    'unreachable' => t('scan.unreachable', ['isbn' => Isbn::format($isbn)]),
                    default       => t('scan.nothing', ['isbn' => Isbn::format($isbn)]),
                },
                'tried'   => $outcome['tried'],
            ]);
        }

        $data = $found->toArray();

        /* What the owner has decided about these names, on the card where the
         * book is looked at. A merged name is shown as what it became, which
         * is what the book will be given. A removed one is still sent and
         * still saved - out of sight, so that bringing it back later puts it
         * on this book as well - but the card says it is removed rather than
         * showing it like any other label, which is how it was reported: on
         * the card, and then nowhere. */
        $decided = [];
        foreach ($this->app->tags->removedNames($this->app->ownerId) as $removed) {
            $decided[$removed['slug']] = $removed['into'];
        }
        $tagsShown = [];
        $data['tags_removed'] = [];
        foreach ($data['tags'] as $tagName) {
            $slug = Text::slug((string) $tagName, 190);
            if (!array_key_exists($slug, $decided)) {
                $tagsShown[] = $tagName;
            } elseif ($decided[$slug] !== null) {
                $tagsShown[] = $decided[$slug];
            } else {
                $tagsShown[] = $tagName;
                $data['tags_removed'][] = $tagName;
            }
        }
        $data['tags'] = array_values(array_unique($tagsShown));

        /* The best source for a German book is the DNB, and it has no covers
         * at all. So the cover services are asked directly rather than a bare
         * placeholder being shown - the same step took the nightly job's cover
         * rate from 8% to 40%, and adding MVB to it took the shelf from half
         * covered to nearly whole.
         *
         * The order is CoverFinder's, not a second opinion: what the scanner
         * shows now has to be what the book ends up with.
         *
         * The picture travels to the card as a thumbnail rather than as an
         * address. Handing the browser the catalogue's own URL looked like it
         * worked and did not: portal.dnb.de answers a browser with "Making
         * sure you're not a bot!", so the card showed an empty frame while
         * the book, saved a second later, had its cover - the fault was
         * invisible on the one screen where it happened.
         *
         * Fetching it here is also a stronger test than the HEAD request this
         * replaces: bytes that decode as an image prove there is a cover,
         * where a 200 only proved there was an answer. */
        $previews = new CoverPreviews($this->app->config->str('api_contact'));

        if ($data['cover_url'] === null) {
            foreach (CoverFinder::coverServices($isbn) as [$url, $source, $attribution]) {
                $preview = $previews->forUrl($url);
                if ($preview !== null) {
                    $data['cover_url'] = $url;
                    $data['cover_source'] = $source;
                    $data['attribution'] = $attribution;
                    $data['cover_preview'] = $preview;
                    break;
                }
            }
        } else {
            /* A cover the metadata source named. If the thumbnail does not
               come back the address still travels on to be saved - it is the
               display that is missing, not the cover. */
            $data['cover_preview'] = $previews->forUrl($data['cover_url']);
        }

        /* The series, which the plain record does not carry - it exists only
           in the MARC one, so this is a second request. Made here, where one
           person is adding one book and wants it complete, and not in the
           nightly job, which would double its load on the catalogue for a
           field most books do not have. */
        if ($found->source === 'dnb') {
            $series = (new DnbLookup(new HttpClient($this->app->config->str('api_contact'))))
                ->seriesFor($isbn);
            if ($series !== null) {
                $data['series'] = $series['name'];
                $data['series_index'] = $series['index'];
            }
        }

        $data['isbn_formatted'] = Isbn::format($isbn);
        $data['source_label'] = t('scan.found.via', ['source' => $this->sourceLabel($found->source)]);

        return Response::json(['found' => true, 'book' => $data, 'tried' => $outcome['tried']]);
    }

    /** POST /api/book - store what the lookup found, once confirmed. */
    public function store(Request $request): Response
    {
        $guard = $this->requireSignedInJson();
        if ($guard !== null) {
            return $guard;
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return Response::json(['error' => t('error.csrf')], 400);
        }

        $isbn = Isbn::normalize($request->post('isbn'));
        $title = trim($request->post('title'));
        if ($title === '') {
            return Response::json(['error' => t('scan.invalid.isbn')], 422);
        }

        if ($isbn !== null && $this->app->books->findByIsbn($this->app->ownerId, $isbn) !== null) {
            return Response::json(['error' => t('scan.duplicate')], 409);
        }

        /* The series the card showed - but only if the shelf already keeps
         * one under that name.
         *
         * The field had travelled with this form since the scanner learned to
         * read a series and was received by nobody, so a scanned book landed
         * without the series the card had just named. Reading it fixed that
         * and brought a second thing: the catalogue founded series. "dtv
         * 13697" is the publisher's stock number for an ISBN ending 13697-6,
         * and it arrived on the shelf as a series called dtv.
         *
         * A catalogue may file a book into a series somebody keeps. Starting
         * one is a decision, and it stays with the person making it. */
        $seriesId = $this->app->series->findByName($this->app->ownerId, $request->post('series'));
        $volume = Input::volumeSpan($request->post('series_index'));

        $this->app->pdo->beginTransaction();
        try {
            $bookId = $this->app->books->insert($this->app->ownerId, [
                'isbn13'         => $isbn,
                'isbn10'         => $isbn !== null ? Isbn::to10($isbn) : null,
                'title'          => mb_substr($title, 0, 500),
                'subtitle'       => Input::text($request->post('subtitle'), 500),
                'publisher'      => Input::text($request->post('publisher'), 255),
                'published_year' => Input::int($request->post('published_year'), 1400, 2100),
                'page_count'     => Input::int($request->post('page_count'), 1, 30000),
                'language'       => Input::text($request->post('language'), 3),
                'binding'        => Input::oneOf($request->post('binding'), ['hardcover', 'paperback', 'ebook', 'audiobook']),
                'price'          => Input::price($request->post('price')),
                'acquisition_type' => Input::oneOf(
                    $request->post('acquisition_type'),
                    ['purchase', 'review_copy', 'gift', 'prize', 'loan', 'swap']
                ),
                'acquired_at'    => (new \DateTimeImmutable())->format('Y-m-d'),
                'reading_status' => Input::oneOf($request->post('reading_status'), ['read', 'unread', 'abandoned', 'reading']) ?? 'unread',
                'series_id'      => $seriesId,
                'series_index'   => $seriesId === null ? null : $volume[0],
                'series_index_end' => $seriesId === null ? null : $volume[1],
            ]);

            foreach ($this->decodeAuthors($request->post('authors')) as $position => $person) {
                $authorId = $this->app->authors->findOrCreate($this->app->ownerId, $person['name']);
                $this->app->authors->link($bookId, $authorId, $person['role'], $position);
            }

            foreach ($this->decodeTags($request->post('tags')) as $tagName) {
                $tagId = $this->app->tags->findOrCreate($this->app->ownerId, $tagName);
                $this->app->tags->link($bookId, $tagId);
            }

            $this->app->pdo->commit();
        } catch (Throwable $e) {
            if ($this->app->pdo->inTransaction()) {
                $this->app->pdo->rollBack();
            }
            ErrorLog::record($e, 'saving a scanned book');

            return Response::json(['error' => t('error.500.title')], 500);
        }

        // Outside the transaction on purpose: the book is catalogued either
        // way, and a slow or missing cover must not undo that.
        $coverUrl = $request->post('cover_url');
        $coverSource = Input::oneOf($request->post('cover_source'), [
            CoverRepository::SOURCE_MVB,
            CoverRepository::SOURCE_GOOGLE,
            CoverRepository::SOURCE_OPENLIBRARY,
        ]);
        if ($coverUrl !== '' && $coverSource !== null) {
            $width = $this->fetchCover($bookId, $coverUrl, $coverSource, $isbn, $request->post('cover_attribution'));

            /* The picture the card showed is the one that gets saved - that
             * much has to stay true, or the confirmation on screen is a
             * different book's cover. What was missing is the step after:
             * some sources answer with a third of the width the detail page
             * draws, and there was no second look. A scanned book kept its
             * thumbnail for good, while the same book added by hand went
             * through the services and came out sharp.
             *
             * So when what arrived is too small, the services are asked as
             * well and every answer is kept; the repository picks between
             * them. When it is big enough - which is the German case, where
             * MVB answers at 599 - nothing extra is fetched at all. */
            if ($isbn !== null && $width !== null && $width < CoverFinder::MIN_GOOD_WIDTH) {
                try {
                    (new CoverFinder(
                        $this->app->lookup,
                        $this->app->covers,
                        new CoverStorage(PROJECT_ROOT . '/public/covers')
                    ))->fromServices($bookId, $isbn);
                } catch (Throwable $e) {
                    error_log('[regal] cover top-up failed for ' . $isbn . ': ' . $e->getMessage());
                }
            }
        }

        $book = $this->app->books->findByIsbn($this->app->ownerId, (string) $isbn);

        return Response::json([
            'saved'   => true,
            'id'      => $bookId,
            'slug'    => $book['slug'] ?? '',
            'message' => t('scan.saved', ['title' => $title]),
        ]);
    }

    /**
     * POST /api/cover - the photograph taken at the same moment as the scan.
     *
     * This is the cover source that always works and is unambiguously ours to
     * publish; the file is re-encoded on the way in, which also removes the
     * GPS coordinates a phone writes into every photo.
     */
    public function uploadCover(Request $request): Response
    {
        $guard = $this->requireSignedInJson();
        if ($guard !== null) {
            return $guard;
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return Response::json(['error' => t('error.csrf')], 400);
        }

        $bookId = (int) $request->post('book_id');
        $book = $this->app->books->findById($this->app->ownerId, $bookId);
        if ($book === null) {
            return Response::json(['error' => t('error.404.title')], 404);
        }

        $upload = $request->file('cover');
        if ($upload === null) {
            return Response::json(['error' => 'no_file'], 422);
        }

        try {
            $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
            $stored = $storage->storeUpload(
                $upload,
                (string) ($book['isbn13'] ?? $book['slug']) . '-own'
            );
        } catch (Throwable $e) {
            ErrorLog::record($e, 'storing a cover photograph');

            return Response::json(['error' => 'bad_image'], 422);
        }

        $this->app->covers->save(
            $bookId,
            CoverRepository::SOURCE_OWN,
            $stored['path'],
            null,
            null,
            $stored['width'],
            $stored['height']
        );

        return Response::json(['saved' => true, 'url' => '/covers/' . $stored['path']]);
    }

    /**
     * Download a cover once and serve it from here afterwards.
     *
     * Copying rather than embedding is what lets every visitor see covers
     * without a consent banner - no visitor ever contacts Google or the
     * Internet Archive. Failure is logged and ignored: a book without a cover
     * is still a catalogued book.
     */
    private function fetchCover(int $bookId, string $url, string $source, ?string $isbn, string $attribution): ?int
    {
        try {
            $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
            $stored = $storage->storeRemote($url, (string) ($isbn ?? $bookId) . '-' . $source);
            $this->app->covers->save(
                $bookId,
                $source,
                $stored['path'],
                $url,
                Input::text($attribution, 255),
                $stored['width'],
                $stored['height']
            );

            // How wide it turned out, so the caller can decide whether that
            // is good enough to stop at.
            return $stored['width'];
        } catch (Throwable $e) {
            error_log('[regal] cover fetch failed for ' . $url . ': ' . $e->getMessage());
        }

        return null;
    }

    /** POST /api/cover/delete - discard a cover taken moments ago. */
    public function deleteCover(Request $request): Response
    {
        $guard = $this->requireSignedInJson();
        if ($guard !== null) {
            return $guard;
        }
        if (!$this->app->csrf->isValid($request->allPost())) {
            return Response::json(['error' => t('error.csrf')], 400);
        }

        $bookId = (int) $request->post('book_id');
        if ($this->app->books->findById($this->app->ownerId, $bookId) === null) {
            return Response::json(['error' => t('error.404.title')], 404);
        }

        $paths = $this->app->covers->remove($bookId);
        $storage = new CoverStorage(PROJECT_ROOT . '/public/covers');
        foreach ($paths as $path) {
            $storage->delete($path);
        }

        return Response::json(['removed' => true]);
    }

    // ------------------------------------------------------------ helpers

    private function requireSignedInJson(): ?Response
    {
        return $this->app->auth->isSignedIn()
            ? null
            : Response::json(['error' => t('auth.required')], 401);
    }

    /**
     * A short window counted per address. Generous enough that a real
     * scanning session never notices, tight enough that the endpoint is not
     * worth borrowing.
     */
    private function withinRateLimit(?string $ip): bool
    {
        if ($ip === null) {
            return true;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        return $this->app->lookupHits->allow($packed, self::LOOKUPS_PER_MINUTE, new \DateTimeImmutable());
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            'dnb'         => 'Deutsche Nationalbibliothek',
            'google'      => 'Google Books',
            'openlibrary' => 'Open Library',
            default       => $source,
        };
    }

    /** @return list<array{name: string, role: string}> */
    private function decodeAuthors(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $people = [];
        foreach (array_slice($decoded, 0, 20) as $entry) {
            $name = Text::tidyName((string) ($entry['name'] ?? ''));
            if ($name === '' || Text::isPlaceholderName($name)) {
                continue;
            }
            $role = (string) ($entry['role'] ?? 'author');
            $people[] = [
                'name' => mb_substr($name, 0, 255),
                'role' => in_array($role, ['author', 'illustrator', 'translator', 'editor', 'narrator'], true) ? $role : 'author',
            ];
        }

        return $people;
    }

    /** @return list<string> */
    private function decodeTags(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($tag): string => mb_substr(trim((string) $tag), 0, 190),
            array_slice($decoded, 0, 8)
        )));
    }
}
