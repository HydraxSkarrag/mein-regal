<?php
declare(strict_types=1);

namespace App\Import;

/** A file full of books, whichever product wrote it. */
interface ImportSource
{
    /** @return iterable<int, ImportedBook> position in the file (from 1) => book */
    public function books(): iterable;
}
