<?php
/**
 * Searching with more than one word.
 *
 * The whole line used to be one piece of text, looked for in one column at a
 * time. "Harry Potter" worked because a title says exactly that; "Rowling
 * Harry Potter" found nothing, because no title and no name does.
 */
declare(strict_types=1);

use App\Repository\AuthorRepository;
use App\Repository\BookRepository;
use App\Repository\SeriesRepository;
use App\Repository\UserRepository;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/support/TestDatabase.php';

$wordPdo = TestDatabase::fresh();
(new UserRepository($wordPdo))->create('m@example.org', 'ein-langes-passwort', 'M');
$wordBooks = new BookRepository($wordPdo);
$wordAuthors = new AuthorRepository($wordPdo);
$wordSeries = (new SeriesRepository($wordPdo))->findOrCreate(1, 'Tintenwelt', $wordMade);

$wordPotter = $wordBooks->insert(1, ['title' => 'Harry Potter und der Stein der Weisen', 'isbn13' => '9783551354013']);
$wordBooks->replaceAuthors(1, $wordPotter, [['name' => 'J. K. Rowling', 'role' => 'author']], $wordAuthors);
$wordInk = $wordBooks->insert(1, ['title' => 'Tintenherz', 'isbn13' => '9783791504650', 'series_id' => $wordSeries, 'series_index' => 1.0]);
$wordBooks->replaceAuthors(1, $wordInk, [['name' => 'Cornelia Funke', 'role' => 'author']], $wordAuthors);
$wordBooks->insert(1, ['title' => 'Harry und die Hunde']);

$wordFound = static fn (string $typed): array => array_column($wordBooks->search(1, ['search' => $typed, 'sort' => 'title'])['rows'], 'title');

Assert::group('Every word has to be found, wherever it stands');

$wordStone = ['Harry Potter und der Stein der Weisen'];
Assert::same('the title as it is written', $wordFound('Harry Potter'), $wordStone);
Assert::same('author and title together', $wordFound('Rowling Harry Potter'), $wordStone);
Assert::same('in any order', $wordFound('Potter Harry'), $wordStone);
Assert::same('with odd spacing', $wordFound("  Potter \t Harry "), $wordStone);
Assert::same('the name as a catalogue writes it', $wordFound('Funke, Cornelia'), ['Tintenherz']);
Assert::same('one word that fits nowhere is enough to find nothing', $wordFound('Harry Potter Funke'), []);
Assert::same('a single word finds what it always did', count($wordFound('Harry')), 2);
Assert::same('the name of the series counts', $wordFound('Tintenwelt Funke'), ['Tintenherz']);
Assert::same('an empty field is no search', count($wordFound('   ')), 3);
Assert::same('and a lone comma is not everything', $wordFound(','), []);
Assert::same('nor is a wall of words a fault', $wordFound(str_repeat('wort ', 500)), []);

Assert::group('An ISBN, however it is written');

foreach (['9783551354013', '978-3-551-35401-3', '978 3 551 35401 3', '3551354014', '3-551-35401-4', '978-3-551-354'] as $typed) {
    Assert::same($typed, $wordFound($typed), $wordStone);
}
