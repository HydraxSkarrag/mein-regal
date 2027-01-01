<?php
/**
 * The order the shelf opens in.
 *
 * "Zuletzt erfasst" suits somebody who is filling a shelf, "Zuletzt gelesen"
 * somebody who is showing one. config.php decides, a visitor's own choice
 * outranks it, and nothing written there can break the front page.
 */
declare(strict_types=1);

use App\Controller\ShelfController;
use App\Repository\BookRepository;

$defaultSort = static fn (string $configured, string $status = ''): string
    => (new ReflectionMethod(ShelfController::class, 'defaultSort'))->invoke(null, $configured, $status);

Assert::group('Default sort: config.php decides');

Assert::same('without the setting it is the newest first', $defaultSort(''), 'recent');
foreach (BookRepository::sorts() as $sort) {
    Assert::same('"' . $sort . '" can be the default', $defaultSort($sort), $sort);
}
Assert::same('a typo falls back rather than failing', $defaultSort('gelesen'), 'recent');

Assert::group('Default sort: last read only where something was read');

Assert::same('the unread pile opens with the newest', $defaultSort('read', 'unread'), 'recent');
Assert::same('so do the books being read', $defaultSort('read', 'reading'), 'recent');
Assert::same('the read ones keep it', $defaultSort('read', 'read'), 'read');
Assert::same('the abandoned ones too, they can carry a date', $defaultSort('read', 'abandoned'), 'read');
Assert::same('another default holds for the pile as well', $defaultSort('title', 'unread'), 'title');

Assert::same(
    'a year of reading is in the order it was read, whatever the setting',
    (new ReflectionMethod(ShelfController::class, 'defaultSort'))->invoke(null, 'title', '', '2026'),
    'read'
);

Assert::group('Default sort: the sample offers what exists');

$sample = require PROJECT_ROOT . '/config.sample.php';
Assert::true('the sample names a real sort', in_array($sample['default_sort'] ?? null, BookRepository::sorts(), true));
$sampleText = (string) file_get_contents(PROJECT_ROOT . '/config.sample.php');
$readme = (string) file_get_contents(PROJECT_ROOT . '/README.md');
foreach (BookRepository::sorts() as $sort) {
    Assert::true('"' . $sort . '" is in the sample', str_contains($sampleText, "'" . $sort . "'"));
    Assert::true('and in the README', str_contains($readme, '`' . $sort . '`'));
}
