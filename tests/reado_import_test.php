<?php
declare(strict_types=1);

use App\Import\CsvReader;
use App\Import\ImportFile;
use App\Import\Importer;
use App\Import\ReadoExport;
use App\Import\SeriesName;
use App\Import\UnreadableExport;
use App\Lookup\BookData;
use App\Lookup\LanguageCode;
use App\Repository\AuthorRepository;
use App\Repository\BookRepository;
use App\Repository\TagRepository;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/support/TestDatabase.php';
require_once PROJECT_ROOT . '/bin/enrich.php';

/** @param array<string, mixed> $own */
$readoBook = static fn (string $id, string $title, array $own = []): array => $own + [
    'primaryLookupId' => $id,
    'identifiers'     => [['kind' => 'isbn', 'value' => $id]],
    'title'           => $title,
    'authors'         => ['Erika Muster'],
    'format'          => 'softcover',
    'pageCount'       => 300,
    'customPageCount' => null,
    'durationMinutes' => null,
    'language'        => 'de',
    'genres'          => ['R-JU', 'R-JU-FA'],
    'seriesId'        => null,
    'seriesIndex'     => null,
    'publisher'       => 'Musterverlag',
    'listPriceCents'  => 1299,
    'priceCents'      => null,
    'status'          => 'stack',
    'rating'          => null,
    'startedOn'       => null,
    'finishedOn'      => null,
    'receivedAt'      => null,
    'inPossession'    => true,
];
/** Thirteen digits with a right check digit, as many as a test wants. */
$readoIsbn = static function (int $n): string {
    $body = '9783' . str_pad((string) $n, 8, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach (str_split($body) as $i => $digit) {
        $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
    }

    return $body . ((10 - $sum % 10) % 10);
};
$readoJson = static fn (array $books, array $journal = []): string => (string) json_encode([
    'schemaVersion' => 4,
    'authUser'      => ['email' => 'somebody@example.org'],
    'library'       => ['books' => $books],
    'newJournal'    => $journal,
], JSON_UNESCAPED_UNICODE);

Assert::group('Reado: one book translated');

$at = static fn (string $utc): int => (new DateTimeImmutable($utc . ' UTC'))->getTimestamp() * 1000;
$first = $readoIsbn(1);
$second = $readoIsbn(2);
$export = new ReadoExport($readoJson([
    $readoBook($first, 'New Wishes', [
        'status' => 'completed', 'rating' => 45, 'finishedOn' => '2026-08-23', 'customPageCount' => 320,
        'seriesId' => 'green valley love__10__04__AAYGQ39', 'seriesIndex' => 7,
    ]),
    $readoBook($second, 'Ein Hörbuch', [
        'format' => 'audio', 'durationMinutes' => 480, 'language' => 'xx', 'listPriceCents' => 1,
        'status' => 'completed', 'finishedOn' => '2026-07-14', 'rating' => 43,
        'identifiers' => [['kind' => 'asin', 'value' => 'B00ARCRTZ0'], ['kind' => 'isbn', 'value' => $second]],
    ]),
], [
    ['type' => 'start', 'at' => $at('2023-05-01 10:00'), 'lookupId' => $first, 'timezoneOffset' => -120, 'localDate' => null],
    // Half past ten at night in UTC is half past midnight where the reader is.
    ['type' => 'complete', 'at' => $at('2023-05-09 22:30'), 'lookupId' => $first, 'timezoneOffset' => -120, 'localDate' => null],
]));
$translated = array_map(static fn ($book): array => $book->columns(), iterator_to_array($export->books()));

Assert::same('tenths of a star become half stars', $translated[1]['rating'], 4.5);
Assert::same('a rating that is no half step is none', $translated[2]['rating'], null);
Assert::same('cents become euros', $translated[1]['price'], 12.99);
Assert::same('one cent is a price nobody knows', $translated[2]['price'], null);
Assert::same('the corrected page count wins', $translated[1]['page_count'], 320);
Assert::same('the binding is translated', [$translated[1]['binding'], $translated[2]['binding']], ['paperback', 'audiobook']);
Assert::same('the playing time comes along', $translated[2]['audio_minutes'], 480);
Assert::same('the language is stored in three letters', $translated[1]['language'], 'ger');
Assert::same('and an unknown one not at all', $translated[2]['language'], null);
Assert::same('the journal knows the day, on the reader\'s own calendar', $translated[1]['finished_at'], '2023-05-10');
Assert::same('and when it began', $translated[1]['started_at'], '2023-05-01');
Assert::same('without a journal the stated day stands', $translated[2]['finished_at'], '2026-07-14');
Assert::same('a shop number is kept where the shelf keeps those', $translated[2]['isbn10'], 'B00ARCRTZ0');
$books = iterator_to_array($export->books());
Assert::same('genre codes are not taken', $books[1]->genre(), null);
Assert::same('the series gets its capitals and its volume', $books[1]->series(), ['name' => 'Green Valley Love', 'index' => 7]);

Assert::group('Reado: the day of a move is not a finish date');

$moved = [];
for ($n = 100; $n < 130; $n++) {
    $moved[] = $readoBook($readoIsbn($n), 'Buch ' . $n, ['status' => 'completed', 'finishedOn' => '2026-08-23']);
}
$export = new ReadoExport($readoJson($moved, [
    ['type' => 'complete', 'at' => $at('2024-02-03 12:00'), 'lookupId' => $readoIsbn(100), 'timezoneOffset' => null, 'localDate' => '2024-02-03'],
]));
$dates = array_map(static fn ($book): ?string => $book->columns()['finished_at'], iterator_to_array($export->books()));
Assert::same('a book in the journal keeps its real day', $dates[1], '2024-02-03');
Assert::same('the others have none rather than a wrong one', array_filter(array_slice($dates, 1)), []);
Assert::same('and the report can say how many', $export->movedDates, 29);

Assert::group('Reado: series names');

Assert::same('spelled as the titles spell it', SeriesName::restore('die veiled-kingdom-serie', ['The Rivaled Crown (Die Veiled-Kingdom-Serie 3)']), 'Die Veiled-Kingdom-Serie');
Assert::same('the name from the titles, the suffix by rule', SeriesName::restore('das reich der sieben höfe-reihe', ['Das Reich der sieben Höfe – Flammen']), 'Das Reich der sieben Höfe-Reihe');
Assert::same('an odd spelling is a spelling', SeriesName::restore('nicht genug', ['besser nICHt (nICHt genug Reihe, Band 3)']), 'nICHt genug');
Assert::same('another apostrophe is no other name', SeriesName::restore("a good girl's guide to murder", ['A Good Girl’s Guide to Murder']), 'A Good Girl’s Guide to Murder');
Assert::same('no title names it: capitals by rule', SeriesName::restore('zimt staffel ii', ['Zimt und weg']), 'Zimt Staffel II');
Assert::same('small words stay small', SeriesName::restore('kinder der nacht', []), 'Kinder der Nacht');
$words = SeriesName::spellings(['Der kleine Bär', 'Die kleine Eule', 'Das ist kleine Kunst']);
Assert::same('an adjective is written as titles write it', SeriesName::restore('geschichten vom kleine mond', [], $words), 'Geschichten vom kleine Mond');

Assert::same('two letters become three', [LanguageCode::toMarc('EN'), LanguageCode::toMarc('gmh'), LanguageCode::toMarc('')], ['eng', 'gmh', null]);

Assert::group('Reado: into an empty shelf');

$pdo = TestDatabase::fresh();
$shelf = new BookRepository($pdo);
$people = new AuthorRepository($pdo);
$importer = new Importer($pdo, $shelf, $people, new TagRepository($pdo));
$file = $readoJson([
    $readoBook($readoIsbn(1), 'New Wishes', ['seriesId' => 'green valley love__10__04__AAYGQ39', 'seriesIndex' => 7, 'rating' => 50, 'status' => 'completed']),
    $readoBook($readoIsbn(2), 'New Memories', ['seriesId' => 'green valley love__10__04__AAZZZ99', 'seriesIndex' => 8]),
    $readoBook($readoIsbn(3), 'Weggegeben', ['inPossession' => false, 'status' => null]),
    $readoBook($readoIsbn(4), 'Ein Wunsch', ['status' => 'wishlist']),
    $readoBook('4005556022946', '', ['authors' => []]),
    $readoBook($readoIsbn(5), '', ['authors' => []]),
]);
$dry = $importer->run(new ReadoExport($file), 1, true);
Assert::same('a dry run writes nothing', $shelf->countAll(1), 0);
Assert::same('and names the series it would make', $dry->newSeries, ['Green Valley Love']);
$report = $importer->run(new ReadoExport($file), 1, false);
Assert::same('no errors', $report->errors, []);
Assert::same('the books that are owned are stored', $shelf->countAll(1), 3);
Assert::same('a wish and a book given away are not', $report->notOwned, 2);
Assert::same('nor a thing with neither title nor ISBN', $report->nameless, 1);
Assert::same('dry run and real run agree', [$dry->imported, $dry->newSeries], [$report->imported, $report->newSeries]);
$wishes = $shelf->findByIsbn(1, $readoIsbn(1));
$memories = $shelf->findByIsbn(1, $readoIsbn(2));
Assert::same('two trade numbers of one name are one series', (int) $wishes['series_id'], (int) $memories['series_id']);
Assert::same('with the volume', (float) $memories['series_index'], 8.0);
Assert::same('publisher and language arrive', [$wishes['publisher'], $wishes['language']], ['Musterverlag', 'ger']);

Assert::group('The nightly lookup names a book that came without a title');

$nameless = $shelf->findByIsbn(1, $readoIsbn(5));
$record = new BookData('dnb', title: 'Endlich ein Titel', authors: [['name' => 'Kim Beispiel', 'role' => 'author']]);
Assert::same('something was written', nameFromRecord($shelf, $people, 1, (int) $nameless['id'], $record), true);
$named = $shelf->findByIsbn(1, $readoIsbn(5));
Assert::same('the title', $named['title'], 'Endlich ein Titel');
Assert::same('and the address with it', str_starts_with($named['slug'], 'endlich-ein-titel'), true);
Assert::same('and the person', $people->contributorsOf(1, [(int) $named['id']])[(int) $named['id']][0]['name'], 'Kim Beispiel');
Assert::same('a book that has both is left alone', nameFromRecord($shelf, $people, 1, (int) $wishes['id'], $record), false);

Assert::group('An import into a shelf that has books already');

$pdo = TestDatabase::fresh();
$shelf = new BookRepository($pdo);
$people = new AuthorRepository($pdo);
$importer = new Importer($pdo, $shelf, $people, new TagRepository($pdo));
$add = static function (array $columns, ?string $person = 'Erika Muster') use ($shelf, $people): int {
    $id = $shelf->insert(1, $columns);
    if ($person !== null) {
        $people->link($id, $people->findOrCreate(1, $person), 'author', 0);
    }

    return $id;
};
$blank = $add(['title' => 'Lücken', 'isbn13' => $readoIsbn(1), 'reading_status' => 'read'], null);
$full = $add(['title' => 'Mein Titel', 'isbn13' => $readoIsbn(2), 'reading_status' => 'read', 'rating' => 4, 'price' => 5.0, 'publisher' => 'Meiner', 'finished_at' => '2020-01-01']);
$unread = $add(['title' => 'Uneins', 'isbn13' => $readoIsbn(3), 'reading_status' => 'unread']);
$noIsbn = $add(['title' => 'Ohne Nummer', 'reading_status' => 'unread']);
$edition = $add(['title' => 'Zwei Ausgaben', 'isbn13' => $readoIsbn(5), 'reading_status' => 'unread']);

$file = $readoJson([
    $readoBook($readoIsbn(1), 'Lücken', ['status' => 'completed', 'rating' => 35, 'finishedOn' => '2026-03-04']),
    $readoBook($readoIsbn(2), 'Ihr Titel', ['status' => 'completed', 'rating' => 45, 'finishedOn' => '2026-03-04']),
    $readoBook($readoIsbn(3), 'Uneins', ['status' => 'completed', 'rating' => 50, 'finishedOn' => '2026-03-04']),
    $readoBook($readoIsbn(4), 'Ohne Nummer'),
    $readoBook($readoIsbn(6), 'Zwei Ausgaben'),
]);
$report = $importer->run(new ReadoExport($file), 1, false);
Assert::same('no errors', $report->errors, []);
Assert::same('four were known, one is new', [$report->known, $report->imported], [4, 1]);
Assert::same('the new one is another edition', $report->added, ['Zwei Ausgaben']);

$book = $shelf->findById(1, $blank);
Assert::same('a blank is filled', [$book['publisher'], (float) $book['price'], (float) $book['rating'], $book['finished_at']], ['Musterverlag', 12.99, 3.5, '2026-03-04']);
Assert::same('and somebody wrote it', count($people->contributorsOf(1, [$blank])[$blank] ?? []), 1);
$book = $shelf->findById(1, $full);
Assert::same('what is there stays', [$book['title'], $book['publisher'], (float) $book['price'], (float) $book['rating'], $book['finished_at']], ['Mein Titel', 'Meiner', 5.0, 4.0, '2020-01-01']);
$book = $shelf->findById(1, $unread);
Assert::same('a disagreement about the status is not settled', [$book['reading_status'], $book['finished_at'], $book['rating']], ['unread', null, null]);
Assert::same('but both disagreements are reported', array_column($report->differences, 'title'), ['Mein Titel', 'Uneins']);
Assert::same('a book without an ISBN is known by title and author, and gets one', $shelf->findById(1, $noIsbn)['isbn13'], $readoIsbn(4));

$again = $importer->run(new ReadoExport($file), 1, false);
Assert::same('a second run changes nothing', [$again->imported, $again->filled, $shelf->countAll(1)], [0, 0, 6]);

$pdo = TestDatabase::fresh();
$shelf = new BookRepository($pdo);
$importer = new Importer($pdo, $shelf, new AuthorRepository($pdo), new TagRepository($pdo));
$importer->run(new CsvReader(__DIR__ . '/fixtures/bookstats_sample.csv'), 1, false);
$importer->run(new CsvReader(__DIR__ . '/fixtures/bookstats_sample.csv'), 1, false);
Assert::same('the same holds for Bookstats read twice', $shelf->countAll(1), 6);

Assert::group('Which export a file is');

$refused = static function (string $content): bool {
    $path = (string) tempnam(sys_get_temp_dir(), 'regal');
    file_put_contents($path, $content);
    try {
        ImportFile::open($path);

        return false;
    } catch (UnreadableExport) {
        return true;
    } finally {
        unlink($path);
    }
};
Assert::true('the Bookstats CSV is recognised', ImportFile::open(__DIR__ . '/fixtures/bookstats_sample.csv') instanceof CsvReader);
Assert::same('a JSON of something else is refused', $refused('{"books": []}'), true);
Assert::same('so is broken JSON', $refused('{"library": '), true);
Assert::same('and a CSV of something else', $refused("a;b\n1;2\n"), true);

$path = (string) tempnam(sys_get_temp_dir(), 'regal');
file_put_contents($path, $file);
Assert::true('the Reado JSON is recognised whatever it is called', ImportFile::open($path) instanceof ReadoExport);
unlink($path);
if (class_exists(ZipArchive::class)) {
    $zip = new ZipArchive();
    $path .= '.zip';
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('abc-2026-12-14.json', $file);
    $zip->close();
    Assert::same('and so is the ZIP it arrives in', count(iterator_to_array(ImportFile::open($path)->books())), 5);
    unlink($path);
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('readme.txt', 'nothing');
    $zip->close();
    Assert::same('a ZIP without one is refused', $refused((string) file_get_contents($path)), true);
    unlink($path);
}
