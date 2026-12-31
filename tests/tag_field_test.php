<?php
/**
 * A tag with a comma in its name survives being saved.
 *
 * The field separates names with commas, and "Atlanten, Karten & Pläne" is
 * one name. Opening such a book and saving it unchanged left it with two
 * labels nobody had made and without the one it had - on 22 books of one
 * shelf, one careless save away each.
 *
 * The notation exists twice, in PHP and in tags.js, because the field works
 * without JavaScript too. So the same list goes through both.
 */
declare(strict_types=1);

use App\Content\TagField;

Assert::group('Tag names in one field, there and back');

$tagLists = [
    'plain names stay as they always were' => ['Fantasy', 'New Adult'],
    'a comma inside a name'   => ['Atlanten, Karten & Pläne', 'Reisen'],
    'two of them'             => ['Reisen', 'Film, Kunst & Kultur', 'Lexika, Hand- & Jahrbücher'],
    'quotation marks inside'  => ['Das "grüne" Regal', 'Krimi'],
    'quotation marks and a comma' => ['Bände "eins", "zwei"', 'Krimi'],
    'a name that starts with one' => ['"Zitate"', 'Krimi'],
    'none at all'             => [],
];
foreach ($tagLists as $case => $names) {
    Assert::same($case, TagField::parse(TagField::format($names)), $names);
}
Assert::same('and plain names carry no marks', TagField::format(['Fantasy', 'New Adult']), 'Fantasy, New Adult');

Assert::group('What people type into it');

$typedTags = [
    'Fantasy,Krimi ,  Reisen'     => ['Fantasy', 'Krimi', 'Reisen'],
    ', Fantasy,, Krimi,'          => ['Fantasy', 'Krimi'],
    '"Karten, Pläne" , Krimi'     => ['Karten, Pläne', 'Krimi'],
    'Das "grüne" Regal, Krimi'    => ['Das "grüne" Regal', 'Krimi'],
    '"nie geschlossen, Krimi'     => ['"nie geschlossen', 'Krimi'],
    '   '                         => [],
    ''                            => [],
];
foreach ($typedTags as $typed => $names) {
    Assert::same('"' . $typed . '"', TagField::parse((string) $typed), $names);
}
Assert::same('a damaged byte costs no other name', count(TagField::parse("Fantasy, Kr\xE4mi, Reisen")), 3);

Assert::group('The script reads and writes the same');

$tagScript = (string) file_get_contents(PROJECT_ROOT . '/public/js/tags.js');
$tagNotation = preg_match('#/\* notation:start.*?\*/(.*?)/\* notation:end \*/#s', $tagScript, $found) === 1 ? $found[1] : '';
Assert::true('the notation is still marked in tags.js', $tagNotation !== '');

$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "  --    no node here, the script's half is not run\n";
} else {
    $tagInput = json_encode(['lists' => array_values($tagLists), 'typed' => array_map(strval(...), array_keys($typedTags))]);
    $tagFile = (string) tempnam(sys_get_temp_dir(), 'regaltags');
    file_put_contents($tagFile, $tagNotation . "\nvar given = " . $tagInput . ";\n"
        . 'console.log(JSON.stringify({ joined: given.lists.map(join), split: given.typed.map(split) }));');
    $tagAnswer = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tagFile)), true);
    unlink($tagFile);
    Assert::same('it joins as the server does', $tagAnswer['joined'] ?? null, array_values(array_map(TagField::format(...), $tagLists)));
    Assert::same('and takes apart as the server does', $tagAnswer['split'] ?? null, array_values($typedTags));
}
