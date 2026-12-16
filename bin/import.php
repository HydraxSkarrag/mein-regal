<?php
/**
 * Import a Bookstats CSV export or a Reado data export (ZIP or JSON).
 *
 *   php bin/import.php --file=Bücher.csv                 dry run, writes nothing
 *   php bin/import.php --file=Bücher.csv --commit        actually import
 *   php bin/import.php --file=reado.zip                  the same for Reado
 *   php bin/import.php --file=Bücher.csv --sqlite=/tmp/x.sqlite   local trial
 *
 * Always run it without --commit first and read the report.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Import\ImportFile;
use App\Import\Importer;
use App\Import\UnreadableExport;
use App\Repository\AuthorRepository;
use App\Repository\BookRepository;
use App\Repository\TagRepository;

$options = getopt('', ['file:', 'commit', 'owner::', 'sqlite::', 'encoding::']);
$file = $options['file'] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "Usage: php bin/import.php --file=<export.csv|reado.zip> [--commit] [--owner=1]\n");
    exit(1);
}

$dryRun = !array_key_exists('commit', $options);
$ownerId = (int) ($options['owner'] ?? 1);

if (isset($options['sqlite']) && $options['sqlite'] !== false) {
    // Local trial run against a throwaway database, no config.php needed.
    require dirname(__DIR__) . '/tests/support/SqliteSchema.php';
    $path = (string) $options['sqlite'];
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path);
    Database::sqliteDefaults($pdo);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($fresh) {
        Tests\Support\SqliteSchema::apply($pdo, dirname(__DIR__) . '/schema.sql');
    }
} else {
    $pdo = Database::connect(Config::load());
}

try {
    $source = ImportFile::open($file, (string) ($options['encoding'] ?? 'Windows-1252'));
} catch (UnreadableExport $e) {
    fwrite(STDERR, t('maintenance.import.unknown') . ' (' . $e->getMessage() . ")\n");
    exit(1);
}
$importer = new Importer(
    $pdo,
    new BookRepository($pdo),
    new AuthorRepository($pdo),
    new TagRepository($pdo)
);

$started = microtime(true);
$report = $importer->run($source, $ownerId, $dryRun);
echo $report->asText($dryRun);
printf("\nDauer: %.1f s\n", microtime(true) - $started);

exit($report->errors === [] ? 0 : 1);
