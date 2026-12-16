<?php
declare(strict_types=1);

namespace App\Import;

/**
 * One book out of somebody else's export, in this application's terms.
 *
 * The importer knows this and nothing about any product: what a column was
 * called, how a date was written and what a status meant there is settled in
 * the class that implements it.
 */
interface ImportedBook
{
    /** Never empty; BookRepository::UNTITLED where the export names none. */
    public function title(): string;

    public function isbn13(): ?string;

    /**
     * Every ISBN the export knows the book by, the book's own one first.
     *
     * @return list<string>
     */
    public function isbns(): array;

    /** What stood in the ISBN field, usable or not. */
    public function rawIsbn(): string;

    /** @return array{names: list<string>, ambiguous: bool} */
    public function authors(): array;

    /** The author field as it stood, for the report. */
    public function rawAuthors(): string;

    public function genre(): ?string;

    /** The genre field's content where it is a machine identifier, or null. */
    public function unreadableGenre(): ?string;

    /** @return array{name: string, index: ?int}|null */
    public function series(): ?array;

    /**
     * The columns of the books table this export can speak about. A value it
     * does not have is null; reading_status is always set.
     *
     * @return array<string, mixed>
     */
    public function columns(): array;

    /** False for a book that is only listed: a wish, or one given away. */
    public function isOwned(): bool;
}
