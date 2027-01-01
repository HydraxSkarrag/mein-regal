<?php
/**
 * What was read in which year.
 *
 * Two facts have to agree: the date a book was finished and the status that
 * says it was. A book given up carries a date too, and one that has been
 * taken up again still carries the old one - neither was read.
 */
declare(strict_types=1);

use App\Core\Formatter;
use App\Core\Styles;
use App\Core\View;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/support/TestDatabase.php';
require_once __DIR__ . '/support/form_answers_run.php';

$yearPdo = TestDatabase::fresh();
(new UserRepository($yearPdo))->create('m@example.org', 'ein-langes-passwort', 'M');
(new UserRepository($yearPdo))->create('d@example.org', 'noch-ein-passwort', 'D');
$yearBooks = new BookRepository($yearPdo);
foreach ([
    ['Neujahr', 'read', '2025-01-01', 100], ['Silvester', 'read', '2025-12-31', 200],
    ['Ohne Seiten', 'read', '2025-12-02', null], ['Davor', 'read', '2024-12-31', 400],
    ['Danach', 'read', '2026-01-01', 500], ['Abgebrochen', 'abandoned', '2025-05-05', 600],
    ['Noch einmal', 'reading', '2025-06-06', 700], ['Ohne Datum', 'read', null, 800],
    ['Ungelesen', 'unread', null, 900],
] as [$title, $status, $finished, $pages]) {
    $yearBooks->insert(1, ['title' => $title, 'reading_status' => $status, 'finished_at' => $finished, 'page_count' => $pages]);
}
$yearBooks->insert(2, ['title' => 'Fremd', 'reading_status' => 'read', 'finished_at' => '2025-05-05', 'page_count' => 50]);

Assert::group('A year of reading: finished then, and read');

$year2025 = $yearBooks->readIn(1, 2025);
Assert::same('the first and the last day belong to it', $year2025['books'], 3);
Assert::same('its pages are added up', $year2025['pages'], 300);
Assert::same('twelve months, empty ones too', $year2025['months'], [1 => 1, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0, 8 => 0, 9 => 0, 10 => 0, 11 => 0, 12 => 2]);
Assert::same('the years side by side', $yearBooks->finishedPerYear(1), [2024 => 1, 2025 => 3, 2026 => 1]);
Assert::same('a year without a book is nought', $yearBooks->readIn(1, 1999)['books'], 0);
Assert::same('read without a date is counted apart', $yearBooks->countReadUndated(1), 1);

$yearList = $yearBooks->search(1, ['read' => '2025', 'sort' => 'read']);
Assert::same('the shelf lists those books, last read first', array_column($yearList['rows'], 'title'), ['Silvester', 'Ohne Seiten', 'Neujahr']);
foreach ($yearBooks->finishedPerYear(1) as $one => $count) {
    Assert::same($one . ': the column, the page and the shelf agree', [$yearBooks->readIn(1, $one)['books'], $yearBooks->countMatching(1, ['read' => (string) $one])], [$count, $count]);
}

// 100 + 200 + 400 + 500, and the 800 of the one without a date. Not the
// pile, not the one given up, not the one still being read.
Assert::same('pages read are those of the read books, dated or not', (int) $yearBooks->totals(1)['pages'], 2000);

Assert::group('Reading it again');

$again = $yearList['rows'][2];
$yearBooks->update(1, (int) $again['id'], ['reading_status' => 'reading']);
Assert::same('being read, it is in no year', $yearBooks->readIn(1, 2025)['books'], 2);
$yearBooks->update(1, (int) $again['id'], ['reading_status' => 'read', 'finished_at' => '2026-02-02']);
Assert::same('finished, it is in the new one', $yearBooks->finishedPerYear(1)[2026], 2);

Assert::group('The pages');

$yearAnswers = regal_form_answers()['years'] ?? [];
$yearNow = date('Y');
$yearLast = (string) ((int) $yearNow - 1);
$yearPage = (string) ($yearAnswers['page'] ?? '');
Assert::true('the statistics lead to the running year', str_contains($yearPage, 'href="/stats/' . $yearNow . '"'));
Assert::true('and its chart to the one before', str_contains($yearPage, 'href="/stats/' . $yearLast . '" class="chart-link"'));
Assert::same('a year with books and the running one answer, the rest does not', array_column($yearAnswers['asked'] ?? [], 'status'), [200, 200, 404, 404, 404, 404]);
Assert::true('a year leads to its books', str_contains((string) ($yearAnswers['asked'][0]['body'] ?? ''), 'href="/?read=' . $yearLast . '"'));
Assert::true('one without any says what counts', str_contains((string) ($yearAnswers['asked'][1]['body'] ?? ''), e(t('stats.read.none.hint'))) || str_contains((string) ($yearAnswers['asked'][1]['body'] ?? ''), 'finishing date'));
$yearShelf = (string) ($yearAnswers['shelf'] ?? '');
Assert::true('the shelf shows the book', str_contains($yearShelf, 'Im Maerz'));
Assert::true('a search stays within the year', str_contains($yearShelf, '<input type="hidden" name="read" value="' . $yearLast . '">'));
Assert::true('another status leaves it', str_contains($yearShelf, 'href="/?status=unread"'));
Assert::same('a year that is none is no filter', $yearAnswers['nonsense'] ?? null, 200);
Assert::same('private statistics keep their years private', $yearAnswers['private'] ?? null, 302);

Assert::group('The chart, where its columns lead somewhere');

$yearView = new View(PROJECT_ROOT . '/app/templates');
$yearView->share('view', $yearView);
$yearView->share('formatter', new Formatter('de'));
$yearView->share('styles', new Styles());
$yearMonths = $yearView->render('partials.chart_columns', ['series' => ['Jan' => 2, 'Feb' => 0, 'Mär' => 1], 'caption' => 'Monate', 'keepEmpty' => true]);
Assert::same('an empty month keeps its place', substr_count($yearMonths, 'class="chart-label"'), 3);
Assert::same('without a column pretending otherwise', substr_count($yearMonths, 'class="chart-bar'), 2);
Assert::true('a chart without links is one picture', str_contains($yearMonths, 'role="img"'));
$yearLinked = $yearView->render('partials.chart_columns', ['series' => [2025 => 3], 'caption' => 'Jahre', 'href' => static fn ($y): string => '/stats/' . $y]);
Assert::true('one with links is not, or nobody could reach them', str_contains($yearLinked, 'role="group"') && str_contains($yearLinked, 'aria-label="2025: 3"'));
