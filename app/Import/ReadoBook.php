<?php
declare(strict_types=1);

namespace App\Import;

use App\Core\Isbn;
use App\Core\Text;
use App\Lookup\Binding;
use App\Lookup\LanguageCode;
use App\Repository\BookRepository;

/**
 * One book of a Reado export, translated into what this application stores.
 *
 *   * Ratings are tenths: 45 is four and a half stars.
 *   * Money is in cents. What was paid wins over the list price; one cent is
 *     how a catalogue says it does not know.
 *   * Genres are shop codes ("R-JU-FA") with no names anywhere in the file,
 *     so none are taken.
 *   * Neither the year of publication nor a cover is in there, whatever the
 *     field names promise. The nightly lookup finds both by ISBN.
 *
 * When it was read is not this class's to say: that takes the journal and a
 * look at all the other books, so ReadoExport works it out and hands it in.
 */
final class ReadoBook implements ImportedBook
{
    private const STATUS = [
        'completed' => BookRepository::STATUS_READ,
        'stack'     => BookRepository::STATUS_UNREAD,
        'abandoned' => BookRepository::STATUS_ABANDONED,
        'reading'   => BookRepository::STATUS_READING,
    ];

    private const BINDINGS = [
        'hardcover' => Binding::HARDCOVER,
        'softcover' => Binding::PAPERBACK,
        'ebook'     => Binding::EBOOK,
        'audio'     => Binding::AUDIOBOOK,
    ];

    /**
     * @param array<string, mixed>                   $raw
     * @param array{name: string, index: ?int}|null $series
     */
    public function __construct(
        private readonly array $raw,
        private readonly ?string $startedAt = null,
        private readonly ?string $finishedAt = null,
        private readonly ?array $series = null,
    ) {
    }

    public function title(): string
    {
        $title = Text::tidyName($this->text('title'));

        return $title !== '' ? mb_substr($title, 0, 500) : BookRepository::UNTITLED;
    }

    public function isbn13(): ?string
    {
        return $this->isbns()[0] ?? null;
    }

    public function isbns(): array
    {
        $found = [];
        $candidates = [
            $this->text('primaryLookupId'),
            ...$this->identifiers('isbn'),
            ...$this->identifiers('ean'),
            // A shop's own number for a printed book is its ISBN-10.
            ...$this->identifiers('asin'),
        ];
        foreach ($candidates as $value) {
            $isbn = Isbn::normalize($value);
            if ($isbn !== null && !in_array($isbn, $found, true)) {
                $found[] = $isbn;
            }
        }

        return $found;
    }

    public function rawIsbn(): string
    {
        return $this->identifiers('isbn')[0] ?? $this->identifiers('ean')[0] ?? '';
    }

    public function authors(): array
    {
        $names = [];
        foreach ((array) ($this->raw['authors'] ?? []) as $name) {
            $name = is_string($name) ? Text::tidyName($name) : '';
            if ($name !== '' && !Text::isPlaceholderName($name)) {
                $names[] = $name;
            }
        }

        // A list in the file, so there is nothing to take apart or to doubt.
        return ['names' => $names, 'ambiguous' => false];
    }

    public function rawAuthors(): string
    {
        return implode('; ', $this->authors()['names']);
    }

    public function genre(): ?string
    {
        return null;
    }

    public function unreadableGenre(): ?string
    {
        return null;
    }

    public function series(): ?array
    {
        return $this->series;
    }

    public function isOwned(): bool
    {
        return ($this->raw['inPossession'] ?? true) !== false
            && ($this->raw['status'] ?? null) !== 'wishlist';
    }

    public function columns(): array
    {
        $publisher = Text::tidyName($this->text('publisher'));

        return [
            'isbn13'           => $this->isbn13(),
            'isbn10'           => $this->asin(),
            'title'            => $this->title(),
            'publisher'        => $publisher !== '' ? mb_substr($publisher, 0, 255) : null,
            'published_year'   => null,
            'page_count'       => $this->positive('customPageCount') ?? $this->positive('pageCount'),
            'language'         => LanguageCode::toMarc($this->raw['language'] ?? null),
            'binding'          => self::BINDINGS[$this->text('format')] ?? null,
            'price'            => $this->price(),
            'acquisition_type' => null,
            'acquired_at'      => self::date($this->raw['receivedAt'] ?? null),
            'reading_status'   => self::STATUS[$this->text('status')] ?? BookRepository::STATUS_UNREAD,
            'started_at'       => $this->startedAt,
            'finished_at'      => $this->finishedAt,
            'rating'           => $this->rating(),
            'notes'            => null,
            'audio_minutes'    => $this->positive('customDurationMinutes') ?? $this->positive('durationMinutes'),
        ];
    }

    /** "2026-08-23", with or without a time behind it. */
    public static function date(mixed $raw): ?string
    {
        if (!is_string($raw) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|T)/', $raw, $match) !== 1) {
            return null;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]) ? substr($raw, 0, 10) : null;
    }

    /** Tenths of a star, in halves. Anything else is not a rating. */
    private function rating(): int|float|null
    {
        $tenths = $this->positive('rating');
        if ($tenths === null || $tenths > 50 || $tenths % 5 !== 0) {
            return null;
        }

        return $tenths % 10 === 0 ? intdiv($tenths, 10) : $tenths / 10;
    }

    private function price(): ?float
    {
        $cents = $this->positive('priceCents') ?? $this->positive('listPriceCents');

        return $cents !== null && $cents > 1 ? $cents / 100 : null;
    }

    private function asin(): ?string
    {
        $asin = $this->identifiers('asin')[0] ?? '';

        return strlen($asin) === 10 ? $asin : null;
    }

    /** @return list<string> */
    private function identifiers(string $kind): array
    {
        $values = [];
        foreach ((array) ($this->raw['identifiers'] ?? []) as $identifier) {
            if (is_array($identifier) && ($identifier['kind'] ?? null) === $kind && is_string($identifier['value'] ?? null)) {
                $values[] = trim($identifier['value']);
            }
        }

        return $values;
    }

    private function text(string $key): string
    {
        $value = $this->raw[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private function positive(string $key): ?int
    {
        $value = $this->raw[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }
}
