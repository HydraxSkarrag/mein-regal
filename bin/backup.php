<?php
/**
 * Make a copy of everything.
 *
 *   php bin/backup.php
 *   php bin/backup.php --keep=14 --out=/pfad/zum/backup-space
 *
 * Writes three things per run:
 *
 *   regal-YYYY-MM-DD.sql        the database
 *   regal-YYYY-MM-DD.csv        the collection in the original export format
 *   regal-covers-YYYY-MM-DD.zip the cover photographs
 *
 * The covers are in there because they are the one thing that exists nowhere
 * else: bibliographic data can be fetched again from the DNB, but a
 * photograph of her own copy cannot.
 *
 * There is no mysqldump on all-inkl's Privat+ tariff and no shell to run it
 * from, so the dump is written through PDO. That is slower than mysqldump and
 * entirely adequate for a few thousand rows.
 *
 * For the nightly cron this is called through /cron, not from a shell.
 */
declare(strict_types=1);

/*
 * No "exit unless CLI" guard here, deliberately.
 *
 * The /cron endpoint includes this file for its functions, and PHP_SAPI is
 * never 'cli' under a web server - it is 'cgi-fcgi' on the hosting this
 * targets. Such a guard does not protect the file; it kills the request that
 * legitimately included it. That is exactly how the nightly job came to
 * answer 404 and do nothing at all.
 *
 * The file needs no guard: bin/ lives outside the document root and cannot be
 * fetched over HTTP. Whether it *runs* is decided at the bottom, where it
 * checks that it is the program being executed rather than merely included.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

/**
 * Each kind of copy is written, checked, and only then allowed to push out
 * its predecessors.
 *
 * The order is the point. Older copies used to be cleared at the end whatever
 * had happened before, and an archive that could not be written was passed
 * over in silence - so a full disk meant a week of nights that each reported
 * success and took one more good cover archive with them, until there was
 * none. Now a copy that fails throws, the run says FAILED, and what was there
 * yesterday stays there.
 *
 * @return array{files: list<string>, bytes: int, removed: int}
 */
function backup(PDO $pdo, string $directory, int $keepDays, bool $verbose = true): array
{
    if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create ' . $directory);
    }

    $stamp = date('Y-m-d');
    $files = [];
    $removed = 0;

    // Halves of a run the server stopped before it could clear up after
    // itself. An hour old, so that one still being written is left alone.
    foreach (glob($directory . '/regal-*.part*') ?: [] as $left) {
        if (is_file($left) && filemtime($left) < time() - 3600) {
            @unlink($left);
        }
    }

    // ---- the database ---------------------------------------------------
    $sqlPath = $directory . '/regal-' . $stamp . '.sql';
    $rows = dumpDatabase($pdo, $sqlPath);
    $files[] = $sqlPath;
    if ($verbose) {
        printf("  %-44s %7d rows\n", basename($sqlPath), $rows);
    }
    $removed += prune($directory, 'regal-????-??-??.sql', $keepDays, $verbose);

    // ---- the collection, in the format that outlives this application ----
    $csvPath = $directory . '/regal-' . $stamp . '.csv';
    $books = 0;
    writeWhole($csvPath, static function ($handle) use ($pdo, &$books): void {
        $books = (new App\Export\Exporter($pdo))->bookstatsCsv(1, $handle);
    });
    $files[] = $csvPath;
    if ($verbose) {
        printf("  %-44s %7d books\n", basename($csvPath), $books);
    }
    $removed += prune($directory, 'regal-????-??-??.csv', $keepDays, $verbose);

    // ---- the covers -----------------------------------------------------
    $zipPath = $directory . '/regal-covers-' . $stamp . '.zip';
    $covers = archiveCovers(PROJECT_ROOT . '/public/covers', $zipPath);
    if ($covers > 0) {
        $files[] = $zipPath;
        if ($verbose) {
            printf("  %-44s %7d files\n", basename($zipPath), $covers);
        }
        $removed += prune($directory, 'regal-covers-????-??-??.zip', $keepDays, $verbose);
    }

    $bytes = 0;
    foreach ($files as $file) {
        $bytes += (int) filesize($file);
    }

    return ['files' => $files, 'bytes' => $bytes, 'removed' => $removed];
}

/**
 * Write a file completely or not at all.
 *
 * Into a temporary file beside it first, renamed into place once every byte
 * has arrived. A disk that fills up halfway otherwise leaves a dump that ends
 * in the middle of a book, under the name of a good one - and, on a second
 * run the same day, in place of a good one.
 *
 * A short write is not an exception in PHP, only a notice, and the callers
 * write in thousands of small pieces. Rather than have each of them look at
 * what fwrite() returned, the notice is turned into the exception it ought
 * to be, for as long as this file is being written.
 *
 * @param callable(resource): void $write
 */
function writeWhole(string $path, callable $write): void
{
    $partial = $path . '.part';
    $handle = @fopen($partial, 'w');
    if ($handle === false) {
        throw new RuntimeException('Cannot write ' . basename($path));
    }

    set_error_handler(static function (int $severity, string $message) use ($path): bool {
        if (str_contains($message, 'bytes failed with errno')) {
            throw new RuntimeException('Could not write all of ' . basename($path) . ': ' . $message);
        }

        return false;
    });
    try {
        $write($handle);
        if (!fclose($handle) || !rename($partial, $path)) {
            throw new RuntimeException('Cannot put ' . basename($path) . ' in place');
        }
    } finally {
        restore_error_handler();
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (is_file($partial)) {
            @unlink($partial);
        }
    }
}

/**
 * A portable SQL dump.
 *
 * Written through PDO because there is no shell to run mysqldump from. Every
 * value is quoted by the driver rather than by hand - a dump that mangles an
 * apostrophe in a book title is worse than no dump, because the damage only
 * shows on the day it is needed.
 */
function dumpDatabase(PDO $pdo, string $path): int
{
    $rows = 0;
    writeWhole($path, static function ($handle) use ($pdo, &$rows): void {
        $rows = writeDump($pdo, $handle);
    });

    return $rows;
}

/** @param resource $handle */
function writeDump(PDO $pdo, $handle): int
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tables = $driver === 'sqlite'
        ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN)
        : $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    fwrite($handle, "-- Mein Regal, backup taken " . date('c') . "\n");
    fwrite($handle, "-- To restore: import this file in phpMyAdmin.\n");
    fwrite($handle, "-- The tables must exist first; load schema.sql before this.\n");
    fwrite($handle, "--\n");
    fwrite($handle, "-- Note: notes and page texts may contain line breaks, so a single\n");
    fwrite($handle, "-- INSERT statement can span several lines. That is valid SQL; reading\n");
    fwrite($handle, "-- the file line by line will not work.\n");
    fwrite($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

    $total = 0;
    foreach ($tables as $table) {
        // Sessions and rate-limit counters are worthless a day later, and
        // auth tokens are live credentials - none of it belongs in a copy
        // that gets carried around.
        if (in_array($table, ['sessions', 'login_attempts', 'auth_tokens', 'lookup_hits'], true)) {
            continue;
        }

        fwrite($handle, "\n-- " . $table . "\n");
        $rows = $pdo->query('SELECT * FROM ' . $table);

        foreach ($rows as $row) {
            $columns = array_keys($row);
            $values = array_map(
                static fn ($value): string => $value === null ? 'NULL' : $pdo->quote((string) $value),
                array_values($row)
            );
            fwrite($handle, sprintf(
                "INSERT INTO %s (%s) VALUES (%s);\n",
                $table,
                implode(', ', $columns),
                implode(', ', $values)
            ));
            $total++;
        }
    }

    fwrite($handle, "\nSET FOREIGN_KEY_CHECKS=1;\n");

    return $total;
}

/**
 * The photographs, which exist nowhere else.
 *
 * Returns 0 where there is nothing to pack. Where there is and it cannot be
 * packed, it throws: "no covers" and "the covers could not be saved" used to
 * be the same number, and only one of them is fine.
 */
function archiveCovers(string $directory, string $path): int
{
    // Without the extension there is never an archive, tonight or any other
    // night. That is said in the run's own line and is not a failure of it.
    if (!is_dir($directory) || !class_exists(ZipArchive::class)) {
        return 0;
    }

    $covers = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'webp') {
            continue;
        }
        /* The small copies go in too.
         *
         * They used to be skipped, on the grounds that they are regenerated
         * from the originals. Nothing regenerates them: they are written
         * once, by CoverStorage, at the moment a cover is stored, and there
         * is no command that rebuilds them - nor could there be a useful
         * one, since the server this restores onto has no shell to run it.
         *
         * So an archive without them restored a shelf whose every grid tile
         * was a broken image, which is the one thing a backup exists to
         * prevent. They are a tenth of the size of the originals; that is
         * the whole cost of being able to trust the file. */
        $covers[] = $file->getPathname();
    }
    if ($covers === []) {
        return 0;
    }

    /* Beside its final name, like the other two: a failed second run must
       not cost the archive the first one made. */
    $partial = $path . '.part';
    @unlink($partial);
    try {
        $zip = new ZipArchive();
        if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('the covers are not saved: cannot create ' . basename($path));
        }
        foreach ($covers as $cover) {
            $zip->addFile($cover, substr($cover, strlen($directory) + 1));
        }
        /* Nothing is written until here - addFile only takes note of a name -
           so this is the one call that says whether there is an archive. */
        if (!@$zip->close() || !is_file($partial)) {
            throw new RuntimeException('the covers are not saved: ' . basename($path)
                . ' could not be written - is the disk full?');
        }
        if (is_dir($path) || !@rename($partial, $path)) {
            throw new RuntimeException('the covers are not saved: cannot put ' . basename($path) . ' in place');
        }
    } finally {
        if (is_file($partial)) {
            @unlink($partial);
        }
    }

    return count($covers);
}

/**
 * Split a dump into statements without tripping over the contents.
 *
 * A note or a page text may contain a semicolon or a newline, so neither can
 * be used as a boundary on its own. This walks the string and only ends a
 * statement on a semicolon that is outside a quoted value.
 *
 * Restoring through phpMyAdmin needs none of this - it parses SQL properly.
 * It exists so the dump can be checked automatically, which is the only way
 * to know a backup works before the day it is needed.
 *
 * @return list<string>
 */
function splitStatements(string $sql): array
{
    $statements = [];
    $current = '';
    $inString = false;
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];

        if ($inString) {
            $current .= $char;
            if ($char === "'") {
                // Doubled quote inside a string is an escaped quote.
                if ($i + 1 < $length && $sql[$i + 1] === "'") {
                    $current .= $sql[++$i];
                    continue;
                }
                $inString = false;
            }
            continue;
        }

        if ($char === "'") {
            $inString = true;
            $current .= $char;
            continue;
        }
        if ($char === ';') {
            $statement = stripLeadingComments($current);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }

    $tail = stripLeadingComments($current);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

/**
 * Drop the comment lines that precede a statement, keeping the statement.
 *
 * The dump puts a "-- tablename" line before each table's rows, so the first
 * INSERT of every table arrives with a comment glued to its front. Discarding
 * anything that begins with "--" silently threw that row away - one book, one
 * author, one tag, one page, one user, every time. Nothing errored; the copy
 * was simply, quietly incomplete.
 */
function stripLeadingComments(string $statement): string
{
    $lines = preg_split('/\R/', trim($statement)) ?: [];

    // Blank lines have to be skipped too. Several empty tables in a row put
    // their heading comments one after another with blank lines between, and
    // stopping at the first blank left the whole block glued to the front of
    // the next real statement - which then no longer looked like an INSERT
    // and was dropped without a word.
    while ($lines !== []) {
        $line = ltrim($lines[0]);
        if ($line !== '' && !str_starts_with($line, '--')) {
            break;
        }
        array_shift($lines);
    }

    return trim(implode("\n", $lines));
}

/**
 * Older copies of one kind, so the backup space does not fill up unattended.
 *
 * One kind at a time, because each may only go once its own successor is
 * there: a fresh database dump is no reason to throw away the last covers.
 */
function prune(string $directory, string $pattern, int $keepDays, bool $verbose): int
{
    if ($keepDays <= 0) {
        return 0;
    }
    $cutoff = time() - $keepDays * 86400;
    $removed = 0;

    foreach (glob($directory . '/' . $pattern) ?: [] as $file) {
        if (!is_file($file) || filemtime($file) >= $cutoff) {
            continue;
        }
        @unlink($file);
        $removed++;
        if ($verbose) {
            printf("  entfernt: %s\n", basename($file));
        }
    }

    return $removed;
}

// Only when this file is the program being run - including it for its
// functions must not start a run of its own.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $options = getopt('', ['out::', 'keep::', 'sqlite::']);

    if (isset($options['sqlite']) && $options['sqlite'] !== false) {
        $pdo = new PDO('sqlite:' . $options['sqlite']);
        Database::sqliteDefaults($pdo);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $where = (string) $options['sqlite'];
    } else {
        $config = Config::load();
        $pdo = Database::connect($config);
        $where = Database::describe($config);
    }

    try {
        Database::assertSchema($pdo, $where);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }

    $directory = (string) ($options['out'] ?? (PROJECT_ROOT . '/storage/backup'));
    $keep = (int) ($options['keep'] ?? 30);

    $started = microtime(true);
    try {
        $result = backup($pdo, $directory, $keep);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "\nFAILED: " . $e->getMessage() . "\n");
        exit(1);
    }

    printf(
        "\n%d files, %s, in %s (%.1f s)\n",
        count($result['files']),
        number_format($result['bytes'] / 1024 / 1024, 1) . ' MB',
        $directory,
        microtime(true) - $started
    );
}
