<?php
/**
 * Sends forms to the controllers and prints what came back, as JSON.
 *
 * A program of its own, started by tests/rejected_form_test.php: a controller
 * wants a session, and PHP will not start one once a test has printed a line.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once __DIR__ . '/TestDatabase.php';

use App\Controller\BookController;
use App\Controller\PageController;
use App\Controller\ShelfController;
use App\Core\Config;
use App\Core\Request;
use App\Http\Application;
use App\Repository\BookRepository;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use Tests\Support\TestDatabase;

$pdo = TestDatabase::fresh();
(new UserRepository($pdo))->create('m@example.org', 'ein-langes-passwort', 'M');
$books = new BookRepository($pdo);
$tags = new TagRepository($pdo);
$other = $books->insert(1, ['title' => 'Das andere Buch', 'isbn13' => '9783791504650']);
$id = $books->insert(1, ['title' => 'Der Atlas', 'isbn13' => '9783551354013', 'notes' => 'alte Notiz']);
$books->replaceTags(1, $id, ['Atlanten, Karten & Pläne', 'Reisen'], $tags);

session_start();
$token = str_repeat('a', 64);
$_SESSION = ['user_id' => 1, '_csrf' => $token];
$app = new Application(
    new Config(['site_url' => 'http://localhost']),
    new Request('GET', '/', [], [], ['REMOTE_ADDR' => '127.0.0.1']),
    $pdo
);

$count = static fn (): int => $books->countAll(1);
$names = static function () use ($tags, $id): array {
    $names = array_column($tags->forBook(1, $id), 'name');
    sort($names);

    return $names;
};
$save = static function (array $fields, string $sent) use ($app, $books, $id): array {
    $response = (new BookController($app))->save(
        new Request('POST', '/x', [], $fields === [] ? [] : ['_token' => $sent] + $fields),
        ['slug' => $books->findById(1, $id)['slug']]
    );

    return ['status' => $response->status(), 'body' => $response->body()];
};
// What the form itself shows, which is what an unchanged save sends back.
$shown = static function (string $html, string $field): string {
    return preg_match('/name="' . $field . '"\s+value="([^"]*)"/', $html, $found) === 1
        ? html_entity_decode($found[1], ENT_QUOTES)
        : '';
};

$answers = ['signedIn' => $app->auth->isSignedIn()];

$typed = [
    'title' => 'Der neue Atlas', 'subtitle' => 'Neu "getippt"', 'publisher' => 'Neuer Verlag',
    'published_year' => '2024', 'binding' => 'hardcover', 'reading_status' => 'read', 'rating' => '4.5',
    'series' => 'Neue Reihe', 'series_index' => '3', 'notes' => 'eine lange neue Notiz',
    'tags' => '"Karten, neu", Reisen', 'new_genres' => '"Karten, neu"',
    'author_name' => ['Neue Person', ''], 'author_role' => ['translator', 'author'],
    'isbn13' => '978-3-551-35401-0',
];
$answers['wrongIsbn'] = $save($typed, $token);
$answers['takenIsbn'] = $save(['isbn13' => '9783791504650'] + $typed, $token);
$answers['noTitle'] = $save(['title' => ' '] + $typed, $token);
$answers['stale'] = $save($typed, 'stale');
$answers['nothingArrived'] = $save([], $token);
$answers['untouched'] = $books->findById(1, $id)['notes'];

$edit = (new BookController($app))->form(new Request('GET', '/x'), ['slug' => $books->findById(1, $id)['slug']])->body();
$answers['tagField'] = $shown($edit, 'tags');
$answers['editForm'] = $edit;
$answers['savedStatus'] = $save(['title' => 'Der Atlas', 'isbn13' => '9783551354013', 'tags' => $answers['tagField']], $token)['status'];
$answers['tagsAfterSave'] = $names();

$before = $count();
foreach (['create' => 'stale', 'search' => 'stale'] as $action => $sent) {
    $response = (new BookController($app))->blank(new Request('POST', '/book/new', [], [
        '_token' => $sent, 'action' => $action, 'title' => 'Ohne Marke', 'author' => 'Neue Person',
    ]));
    $answers['new'][$action] = ['status' => $response->status(), 'body' => $response->body(), 'added' => $count() - $before];
}
$response = (new BookController($app))->blank(new Request('POST', '/book/new', [], [
    '_token' => $token, 'action' => 'create', 'title' => 'Mit Marke', 'author' => '',
]));
$answers['new']['valid'] = ['added' => $count() - $before];

foreach (['stale' => ['Impressum neu', 'stale'], 'noTitle' => ['', $token]] as $case => [$title, $sent]) {
    $answers['page'][$case] = (new PageController($app))->edit('impressum', new Request('POST', '/x', ['lang' => 'de'], [
        '_token' => $sent, 'title' => $title, 'body' => 'ein langer neuer Rechtstext',
    ]))->body();
}

$answers['farPage'] = (new ShelfController($app))->index(new Request('GET', '/', ['page' => '9223372036854775807']))->status();

// ---- a year of reading, as tests/reading_year_test.php asks for it
$year = (int) date('Y');
$last = (string) ($year - 1);
$books->insert(1, ['title' => 'Im Maerz', 'reading_status' => 'read', 'finished_at' => $last . '-03-14', 'page_count' => 300]);
$stats = new App\Controller\StatsController($app);
$answers['years']['page'] = $stats->page(new Request('GET', '/stats'))->body();
foreach ([$last, (string) $year, (string) ($year - 2), '2026x', '0' . $last, '99999999999999999999'] as $asked) {
    $response = $stats->year(new Request('GET', '/stats/' . $asked), ['year' => $asked]);
    $answers['years']['asked'][] = ['status' => $response->status(), 'body' => $response->body()];
}
$answers['years']['shelf'] = (new ShelfController($app))->index(new Request('GET', '/', ['read' => $last]))->body();
$answers['years']['nonsense'] = (new ShelfController($app))->index(new Request('GET', '/', ['read' => "20' OR"]))->status();
$private = new Application(
    new Config(['site_url' => 'http://localhost', 'public_stats' => false]),
    new Request('GET', '/', [], [], ['REMOTE_ADDR' => '127.0.0.1']),
    $pdo
);
unset($_SESSION['user_id']);
$private = new Application($private->config, $private->request, $pdo);
$answers['years']['private'] = (new App\Controller\StatsController($private))
    ->year(new Request('GET', '/stats/' . $last), ['year' => $last])->status();

echo json_encode($answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
