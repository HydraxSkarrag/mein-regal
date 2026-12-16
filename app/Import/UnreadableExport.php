<?php
declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/** The file is none of the exports this application knows. */
final class UnreadableExport extends RuntimeException
{
}
