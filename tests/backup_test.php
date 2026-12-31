<?php
declare(strict_types=1);

use App\Import\CsvReader;
use App\Import\Importer;
use App\Repository\AuthorRepository;
use App\Repository\BookRepository;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/support/TestDatabase.php';
// Included for splitStatements() and dumpDatabase(); its CLI block is guarded
// so this does not start a backup run.
require_once dirname(__DIR__) . '/bin/backup.php';

Assert::group('Backup: the dump restores');

$makeDb = static function (): PDO {
    $pdo = TestDatabase::fresh();

    return $pdo;
};

$source = $makeDb();
(new UserRepository($source))->create('m@example.org', 'ein-langes-passwort', 'M');
$books = new BookRepository($source);
(new Importer($source, $books, new AuthorRepository($source), new TagRepository($source)))
    ->run(new CsvReader(__DIR__ . '/fixtures/bookstats_sample.csv'), 1, false);

// The values that break naive dumps: an apostrophe, a semicolon, and a
// newline - all three appear in real notes and page texts.
$books->update(1, 1, ['notes' => "Zeile eins\nZeile zwei; mit Semikolon\nund 'Anführungszeichen'"]);
$source->prepare('INSERT INTO pages (owner_id, slug, title, body, updated_at) VALUES (?, ?, ?, ?, ?)')
    ->execute([1, 'ueber', 'Über', "Absatz eins.\n\nAbsatz zwei mit 'Zitat' und ; Semikolon.", '2026-01-01 00:00:00']);

$dumpPath = tempnam(sys_get_temp_dir(), 'regaldump') . '.sql';
$written = dumpDatabase($source, $dumpPath);
Assert::true('rows were written', $written > 0);

$sql = (string) file_get_contents($dumpPath);
$statements = splitStatements($sql);

$target = $makeDb();
$applied = 0;
$failures = [];
foreach ($statements as $statement) {
    if (!str_starts_with($statement, 'INSERT INTO')) {
        continue;
    }
    try {
        $target->exec($statement);
        $applied++;
    } catch (PDOException $e) {
        $failures[] = substr($e->getMessage(), 0, 60);
    }
}

Assert::same('every statement applies cleanly', $failures, []);
Assert::same('and every row arrives', $applied, $written);

// Counting the rows is the whole point: a dump that loses one row per table
// errors nowhere and is simply, quietly incomplete.
foreach (['books', 'authors', 'book_authors', 'tags', 'book_tags', 'pages', 'users'] as $table) {
    Assert::same(
        $table . ' matches row for row',
        (int) $target->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(),
        (int) $source->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn()
    );
}

Assert::same(
    'a note with newlines, a semicolon and quotes survives',
    $target->query('SELECT notes FROM books WHERE id = 1')->fetchColumn(),
    "Zeile eins\nZeile zwei; mit Semikolon\nund 'Anführungszeichen'"
);
Assert::same(
    'so does a page text',
    $target->query("SELECT body FROM pages WHERE slug = 'ueber'")->fetchColumn(),
    "Absatz eins.\n\nAbsatz zwei mit 'Zitat' und ; Semikolon."
);
Assert::same(
    'and an umlaut',
    $target->query("SELECT title FROM books WHERE isbn13 = '9783788640026'")->fetchColumn(),
    'Der kleine Major Tom. Band 2: Rückkehr zur Erde'
);

Assert::group('Backup: credentials stay out of the copy');

// A backup gets carried around and left on other machines. Live sign-in
// tokens have no business travelling with it.
foreach (['auth_tokens', 'login_attempts', 'lookup_hits'] as $table) {
    Assert::same(
        $table . ' is not dumped',
        str_contains($sql, 'INSERT INTO ' . $table . ' '),
        false
    );
}

Assert::group('Backup: the statement splitter');

Assert::same('a plain pair', splitStatements("SELECT 1; SELECT 2;"), ['SELECT 1', 'SELECT 2']);
Assert::same(
    'a semicolon inside a string is not a boundary',
    splitStatements("INSERT INTO t VALUES ('a; b');"),
    ["INSERT INTO t VALUES ('a; b')"]
);
Assert::same(
    'a doubled quote inside a string is not the end of it',
    splitStatements("INSERT INTO t VALUES ('it''s; fine');"),
    ["INSERT INTO t VALUES ('it''s; fine')"]
);
Assert::same(
    'a comment before a statement is dropped, the statement is not',
    splitStatements("-- books\nINSERT INTO t VALUES (1);"),
    ['INSERT INTO t VALUES (1)']
);
Assert::same('a comment on its own yields nothing', splitStatements("-- nur ein Kommentar\n"), []);

Assert::group('Backup: a copy that fails costs no older one');

/* A full disk used to look like this in the log: "backup: 2 files, 7.9 MB,
 * 2 old ones removed" - success, no word about the covers, and one good
 * archive fewer every night. */
$safeDir = sys_get_temp_dir() . '/regal-backup-' . bin2hex(random_bytes(4));
mkdir($safeDir . '/covers/aa', 0o755, true);
file_put_contents($safeDir . '/covers/aa/9783473408061.webp', 'ein Bild');
$thrown = static function (callable $attempt): string {
    try {
        $attempt();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};

$safeZip = $safeDir . '/regal-covers-2026-01-02.zip';
Assert::same('the covers are packed', archiveCovers($safeDir . '/covers', $safeZip), 1);
Assert::true('into an archive that is there', is_file($safeZip));
Assert::same('no covers is not a failure', archiveCovers($safeDir . '/none', $safeDir . '/none.zip'), 0);

mkdir($safeDir . '/regal-covers-2026-01-03.zip');
Assert::true(
    'an archive that cannot be written is one',
    $thrown(static fn () => archiveCovers($safeDir . '/covers', $safeDir . '/regal-covers-2026-01-03.zip')) !== ''
);
Assert::true(
    'a directory that is not there is one as well',
    $thrown(static fn () => archiveCovers($safeDir . '/covers', $safeDir . '/weg/regal-covers-2026-01-03.zip')) !== ''
);

$safeSql = $safeDir . '/regal-2026-01-02.sql';
file_put_contents($safeSql, 'die gute Kopie');
Assert::true('a write that breaks off is reported', $thrown(static fn () => writeWhole($safeSql, static function ($handle): void {
    fwrite($handle, 'halb');
    trigger_error('fwrite(): Write of 8192 bytes failed with errno=28 No space left on device', E_USER_NOTICE);
})) !== '');
Assert::same('and the good copy of the same day is still the good copy', file_get_contents($safeSql), 'die gute Kopie');
writeWhole($safeSql, static fn ($handle) => fwrite($handle, 'die neue Kopie'));
Assert::same('a complete one takes its place', file_get_contents($safeSql), 'die neue Kopie');
Assert::same('and no half is left lying about', glob($safeDir . '/*.part*'), []);

foreach (['regal-2025-01-01.sql', 'regal-2025-01-01.csv', 'regal-covers-2025-01-01.zip'] as $old) {
    file_put_contents($safeDir . '/' . $old, 'alt');
    touch($safeDir . '/' . $old, time() - 90 * 86400);
}
Assert::same('a new dump clears the old dump', prune($safeDir, 'regal-????-??-??.sql', 30, false), 1);
Assert::true('and leaves the old covers alone', is_file($safeDir . '/regal-covers-2025-01-01.zip'));
Assert::true('and the old list', is_file($safeDir . '/regal-2025-01-01.csv'));

foreach (glob($safeDir . '/*') ?: [] as $left) {
    is_file($left) ? unlink($left) : null;
}
unlink($safeDir . '/covers/aa/9783473408061.webp');
array_map(rmdir(...), [$safeDir . '/covers/aa', $safeDir . '/covers', $safeDir . '/regal-covers-2026-01-03.zip', $safeDir]);

unlink($dumpPath);
