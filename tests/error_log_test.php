<?php
/**
 * The error file: one entry per fault, and always room for the newest.
 */
declare(strict_types=1);

use App\Core\ErrorLog;

$logDir = sys_get_temp_dir() . '/regal-errorlog-' . bin2hex(random_bytes(4));
mkdir($logDir);
$logFile = $logDir . '/' . ErrorLog::FILE;
$logBefore = ini_set('error_log', $logDir . '/php.log');
$logRead = static fn (): string => (string) file_get_contents($logFile);

Assert::group('What went wrong is in the file');

$logFault = new RuntimeException('Could not write aa/1.webp', 0, new LogicException('disk full'));
ErrorLog::record($logFault, 'storing a cover', $logDir);
Assert::true('what was being done', str_contains($logRead(), 'RuntimeException while storing a cover'));
Assert::true('the message', str_contains($logRead(), 'Could not write aa/1.webp'));
Assert::true('and the cause under it', str_contains($logRead(), 'caused by LogicException: disk full'));

Assert::group('The same fault again is one entry, not two');

ErrorLog::record($logFault, 'storing a cover', $logDir);
ErrorLog::record($logFault, 'storing a cover', $logDir);
Assert::same('one entry', substr_count($logRead(), 'RuntimeException while'), 1);
Assert::same('with one note of when it came back', substr_count($logRead(), 'again, last at'), 1);
ErrorLog::record(new RuntimeException('something else'), 'saving a book', $logDir);
Assert::same('another fault gets its own', substr_count($logRead(), 'RuntimeException while'), 2);

Assert::group('A full file makes room');

for ($i = 0; $i < 900; $i++) {
    ErrorLog::record(new RuntimeException('Fault number ' . $i . ' ' . str_repeat('x', 80)), 'filling the file', $logDir);
}
Assert::true('it stays small', filesize($logFile) < 70000);
Assert::true('the newest is in it', str_contains($logRead(), 'Fault number 899 '));
Assert::true('the oldest is not', !str_contains($logRead(), 'Fault number 0 '));
Assert::true('and it starts with a whole entry', str_starts_with($logRead(), '['));

ini_set('error_log', (string) $logBefore);
array_map(unlink(...), glob($logDir . '/*') ?: []);
rmdir($logDir);

Assert::group('Nothing that fails for good is said to error_log() alone');

/* Allowed: a catalogue or cover service that does not answer, which is the
 * weather and not a fault, and the connection, which index.php records. */
$logAlone = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PROJECT_ROOT . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php' || $file->getFilename() === 'ErrorLog.php') {
        continue;
    }
    preg_match_all("/error_log\('([^']*)/", (string) file_get_contents($file->getPathname()), $calls);
    foreach ($calls[1] as $call) {
        if (preg_match('/title search|cover after adding|cover top-up|cover fetch|Database connection/', $call) !== 1) {
            $logAlone[] = $file->getFilename() . ': ' . $call;
        }
    }
}
Assert::same('every other one goes to the file', $logAlone, []);
