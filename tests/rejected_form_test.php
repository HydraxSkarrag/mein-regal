<?php
/**
 * A form that is turned down comes back as it was sent.
 *
 * A wrong digit in the ISBN used to bring back the stored book: the message
 * named one field, and every other one had quietly been undone. The same for
 * a page left open too long, which is what happens to long texts.
 */
declare(strict_types=1);

$formSessions = sys_get_temp_dir() . '/regal-forms-' . bin2hex(random_bytes(4));
mkdir($formSessions);
$formOutput = (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [
    PHP_BINARY, '-d', 'session.save_path=' . $formSessions, '-d', 'session.use_cookies=0',
    '-d', 'session.cache_limiter=', '-d', 'display_errors=stderr', __DIR__ . '/support/form_answers.php',
])));
array_map(unlink(...), glob($formSessions . '/*') ?: []);
rmdir($formSessions);
$form = json_decode($formOutput, true);

Assert::group('A rejected save keeps what was typed');

Assert::true('the forms were answered', is_array($form) && $form['signedIn'] === true);
$form = is_array($form) ? $form : [];

foreach (['wrongIsbn' => 'a wrong ISBN', 'takenIsbn' => 'an ISBN another book has', 'stale' => 'a stale page', 'noTitle' => 'no title'] as $case => $name) {
    $html = (string) ($form[$case]['body'] ?? '');
    Assert::same($name . ' is refused', $form[$case]['status'] ?? null, 422);
    $lost = array_values(array_filter([
        'eine lange neue Notiz', 'Neuer Verlag', 'Neu &quot;getippt&quot;', 'value="2024"', 'Neue Reihe', 'Neue Person',
        'name="series_index" inputmode="decimal" autocomplete="off"' . "\n" . '                 value="3"',
        '&quot;Karten, neu&quot;, Reisen', 'id="new-genres" value="&quot;Karten, neu&quot;"',
        'value="hardcover" selected', 'value="read" selected', 'value="4.5" selected', 'value="translator" selected',
    ], static fn (string $piece): bool => !str_contains($html, $piece)));
    Assert::same('and nothing typed is lost', $lost, []);
}
Assert::true('the wrong ISBN is there to be corrected', str_contains((string) ($form['wrongIsbn']['body'] ?? ''), 'value="978-3-551-35401-0"'));
Assert::true('the form still posts to the stored address', str_contains((string) ($form['wrongIsbn']['body'] ?? ''), '/book/der-atlas-9783551354013'));
Assert::same('and the shelf was not touched', $form['untouched'] ?? null, 'alte Notiz');
Assert::true('when nothing arrived, the stored book is shown', str_contains((string) ($form['nothingArrived']['body'] ?? ''), 'alte Notiz'));

Assert::group('An unchanged save changes nothing');

Assert::same('a name with a comma is one in the field', $form['tagField'] ?? null, '"Atlanten, Karten & Pläne", Reisen');
Assert::same('the save goes through', $form['savedStatus'] ?? null, 302);
Assert::same('and it is still one afterwards', $form['tagsAfterSave'] ?? null, ['Atlanten, Karten & Pläne', 'Reisen']);

Assert::group('Adding by hand asks for its token');

foreach (['create', 'search'] as $action) {
    Assert::same($action . ' without one adds nothing', $form['new'][$action]['added'] ?? null, 0);
    Assert::true('and says why', str_contains((string) ($form['new'][$action]['body'] ?? ''), 'form-error'));
    Assert::true('with the title still in the field', str_contains((string) ($form['new'][$action]['body'] ?? ''), 'value="Ohne Marke"'));
}
Assert::same('with one it does', $form['new']['valid']['added'] ?? null, 1);

Assert::group('The page editor keeps its text');

Assert::true('after a stale page', str_contains((string) ($form['page']['stale'] ?? ''), 'ein langer neuer Rechtstext'));
Assert::true('and its title', str_contains((string) ($form['page']['stale'] ?? ''), 'value="Impressum neu"'));
Assert::true('and without a title', str_contains((string) ($form['page']['noTitle'] ?? ''), 'ein langer neuer Rechtstext'));

Assert::group('A page number nobody can count to');

Assert::same('is an empty page, not a fault', $form['farPage'] ?? null, 200);

Assert::group('On a phone: the camera, or a picture already taken');

$photo = (string) ($form['editForm'] ?? '');
Assert::true('one field opens the camera', preg_match('/<input id="cover_photo"[^>]*capture="environment"/', $photo) === 1);
Assert::true('the other lets the phone choose', preg_match('/<input id="cover"(?![^>]*capture)[^>]*>/', $photo) === 1);

Assert::group('The scanner tells a stale page from a fault');

$staleJs = (string) file_get_contents(PROJECT_ROOT . '/public/js/scanner.js');
Assert::same('asked after a lookup, a save and a photograph', substr_count($staleJs, 'if (isStale(reply))'), 3);
Assert::true(
    'and before the lookup calls it a server fault',
    strpos($staleJs, 'if (isStale(reply))') < strpos($staleJs, 'say(text.serverError')
);
