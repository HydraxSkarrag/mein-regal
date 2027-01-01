<?php
/**
 * One year of reading.
 *
 * Two figures, twelve columns and a way to the books. What was read is not
 * listed here: the shelf does that already, with covers and paging, and a
 * second list would be a second thing to keep right.
 *
 * @var int       $year
 * @var list<int> $years newest first
 * @var array{books: int, pages: int, months: array<int,int>} $read
 */
declare(strict_types=1);
?>
<div class="page-head"><h1><?= e(t('stats.read.in', ['year' => (string) $year])) ?></h1></div>

<nav class="chips mb-m" aria-label="<?= e(t('stats.years')) ?>">
  <?php foreach ($years as $option): ?>
  <a class="chip" href="/stats/<?= e((string) $option) ?>"
     aria-current="<?= $option === $year ? 'true' : 'false' ?>"><?= e((string) $option) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($read['books'] === 0): ?>
<p class="empty"><?= e(t('stats.read.none', ['year' => (string) $year])) ?><br>
  <span class="note"><?= e(t('stats.read.none.hint')) ?></span></p>
<?php else: ?>
<div class="metrics">
  <div class="metric">
    <div class="label"><?= e(t('stats.read.books')) ?></div>
    <div class="value"><?= e($formatter->number($read['books'])) ?></div>
  </div>
  <?php if ($read['pages'] > 0): ?>
  <div class="metric">
    <div class="label"><?= e(t('stats.read.pages')) ?></div>
    <div class="value"><?= e($formatter->number($read['pages'])) ?></div>
  </div>
  <?php endif; ?>
</div>

<h2><?= e(t('stats.read.months')) ?></h2>
<?= $view->render('partials.chart_columns', [
    'series'     => array_combine(explode(' ', t('stats.months')), $read['months']),
    'caption'    => t('stats.read.months') . ' ' . $year,
    'formatter'  => $formatter,
    'keepEmpty'  => true,
    'showValues' => true,
    'note'       => $year === $thisYear ? t('stats.year.running') : '',
]) ?>

<p class="mt-m"><a class="btn" href="/?read=<?= e((string) $year) ?>"><?= e(t('stats.read.show')) ?></a></p>
<?php endif; ?>
