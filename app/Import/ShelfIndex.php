<?php
declare(strict_types=1);

namespace App\Import;

use App\Core\Text;
use App\Repository\AuthorRepository;
use App\Repository\BookRepository;

/**
 * Which books are already on the shelf, so an import can recognise them.
 *
 * By ISBN where there is one. By title and person only where one of the two
 * sides has no ISBN: the same title with another ISBN is another edition, and
 * this shelf keeps editions apart.
 */
final class ShelfIndex
{
    /** @var array<string, int> */
    private array $byIsbn = [];
    /** @var array<string, list<int>> */
    private array $byTitle = [];
    /** @var array<int, bool> */
    private array $hasIsbn = [];
    /** @var array<int, list<string>> */
    private array $people = [];

    public function __construct(BookRepository $books, AuthorRepository $authors, int $ownerId)
    {
        $contributors = $authors->contributorsByBook($ownerId);
        foreach ($books->identities($ownerId) as $id => $book) {
            $isbn = (string) ($book['isbn13'] ?? '');
            if ($isbn !== '') {
                $this->byIsbn[$isbn] ??= $id;
            }
            $this->hasIsbn[$id] = $isbn !== '';
            $this->byTitle[Text::fold((string) $book['title'])][] = $id;
            $this->people[$id] = array_map(
                static fn (array $person): string => Text::authorMatchKey($person['name']),
                $contributors[$id] ?? []
            );
        }
    }

    public function isEmpty(): bool
    {
        return $this->hasIsbn === [];
    }

    /** @return array{id: ?int, byTitle: bool, unclear: bool} */
    public function find(ImportedBook $book): array
    {
        foreach ($book->isbns() as $isbn) {
            if (isset($this->byIsbn[$isbn])) {
                return ['id' => $this->byIsbn[$isbn], 'byTitle' => false, 'unclear' => false];
            }
        }
        if ($book->title() === BookRepository::UNTITLED) {
            return ['id' => null, 'byTitle' => false, 'unclear' => false];
        }

        $people = array_map(
            static fn (string $name): string => Text::authorMatchKey(Text::splitRole($name)['name']),
            $book->authors()['names']
        );
        $hits = [];
        foreach ($this->byTitle[Text::fold($book->title())] ?? [] as $id) {
            if ($this->hasIsbn[$id] && $book->isbn13() !== null) {
                continue;
            }
            if ($people === [] || $this->people[$id] === [] || array_intersect($people, $this->people[$id]) !== []) {
                $hits[] = $id;
            }
        }

        // Two that fit are none: guessing would write into the wrong book.
        return [
            'id'      => count($hits) === 1 ? $hits[0] : null,
            'byTitle' => count($hits) === 1,
            'unclear' => count($hits) > 1,
        ];
    }
}
