<?php
declare(strict_types=1);

/**
 * What tests/support/form_answers.php printed, run once for all who ask.
 *
 * @return array<string,mixed>
 */
function regal_form_answers(): array
{
    static $answers = null;
    if ($answers !== null) {
        return $answers;
    }

    $sessions = sys_get_temp_dir() . '/regal-forms-' . bin2hex(random_bytes(4));
    mkdir($sessions);
    $output = (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [
        PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-d', 'session.use_cookies=0',
        '-d', 'session.cache_limiter=', '-d', 'display_errors=stderr', __DIR__ . '/form_answers.php',
    ])));
    array_map(unlink(...), glob($sessions . '/*') ?: []);
    rmdir($sessions);

    return $answers = (array) json_decode($output, true);
}
