<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * A log file the operator can actually reach.
 *
 * PHP's error_log() goes wherever the host decided. On all-inkl it goes
 * nowhere at all until error_log is given a path in .user.ini - their own
 * instructions say so - which means every diagnosis this application wrote
 * for itself was discarded, and the person in front of the broken page was
 * told to look in a control panel for a file that was never written.
 *
 * So it writes its own, next to config.php: above the document root, not
 * fetchable over HTTP, and reachable with the FTP client that put config.php
 * there. error_log() is still called as well, for hosts that do keep one.
 *
 * Every caller is a catch block, which is what shapes the rest of it: a
 * request that could not start, one that ended in a 500, and the ones where
 * the page went on and only said that something had not been saved. Those last
 * used to go to error_log() alone, so the message on screen sent people to a
 * file that held nothing about it.
 *
 * It stays small in two ways. The same fault again does not get an entry of
 * its own, only a new time under the one that is there - a site that is broken
 * and busy says one sentence, not ten thousand. And when the file is full the
 * older half goes, so that a year-old fault cannot keep today's out.
 *
 * What is NOT written here is the ordinary: a cover service that does not
 * answer, a catalogue that is down for a minute. Those stay with error_log().
 *
 * Every failure to write is swallowed: a logger that throws while handling an
 * error replaces a diagnosis with a blank page.
 */
final class ErrorLog
{
    public const FILE = 'boot-error.log';

    private const MAX_BYTES = 65536;

    /** Starts an entry's last line when the same fault has come back. */
    private const AGAIN = '  again, last at ';

    public static function record(Throwable $e, string $phase, string $directory = PROJECT_ROOT): void
    {
        error_log('[regal] ' . $phase . ': ' . $e->getMessage());

        $entry = sprintf(
            "%s while %s\n  %s\n  at %s:%d\n",
            $e::class,
            $phase,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );

        $previous = $e->getPrevious();
        if ($previous !== null) {
            // The cause, which is usually the sentence somebody needs: a
            // StartupError says "the database refused the connection", and
            // the PDOException underneath it says which host and why.
            $entry .= '  caused by ' . $previous::class . ': ' . $previous->getMessage() . "\n";
        }

        $path = $directory . '/' . self::FILE;
        $written = (string) @file_get_contents($path);

        $last = preg_replace('/^' . preg_quote(self::AGAIN, '/') . '.*\n\z/m', '', $written) ?? $written;
        $written = str_ends_with($last, '] ' . $entry)
            ? $last . self::AGAIN . date('c') . "\n"
            : self::shortened($written) . '[' . date('c') . '] ' . $entry;

        @file_put_contents($path, $written, LOCK_EX);
    }

    /** The newer half of a file that is full, starting at a whole entry. */
    private static function shortened(string $written): string
    {
        if (strlen($written) < self::MAX_BYTES) {
            return $written;
        }
        $half = substr($written, -intdiv(self::MAX_BYTES, 2));
        $start = strpos($half, "\n[");

        return $start === false ? '' : substr($half, $start + 1);
    }
}
