<?php
/**
 * A column chart as inline SVG, drawn on the server.
 *
 * Not a library, but not austere either: gridlines, a value axis, and a hover
 * state that names the exact figure. The rule the site lives by is that
 * nothing is fetched from another host - self-hosted markup and CSS may be as
 * elaborate as they need to be.
 *
 * @var array<int|string,int> $series
 * @var string                $caption
 * @var bool                  $partialLast last bucket still filling up
 * @var bool                  $keepEmpty   draw the place of a bucket holding nothing
 * @var bool                  $showValues  write each figure above its column
 * @var ?callable(int|string): string $href where a column leads, if anywhere
 */
declare(strict_types=1);

$keepEmpty = $keepEmpty ?? false;
$href = $href ?? null;
if (!$keepEmpty) {
    $series = array_filter($series, static fn (int $n): bool => $n > 0);
}
if ($series === [] || max($series) < 1) {
    return;
}

$width = 720;
$height = 200;
$padLeft = 34;
$padBottom = 26;
$padTop = 10;

$max = max($series);
// Four equal steps of a round size; see App\Core\ChartScale.
$tick = App\Core\ChartScale::step($max);
$lines = App\Core\ChartScale::lines($max);
$niceMax = App\Core\ChartScale::top($max);

$count = count($series);
$plotWidth = $width - $padLeft;
$slot = $plotWidth / $count;
$barWidth = max(1.5, min(30.0, $slot * 0.7));
$plotHeight = $height - $padBottom - $padTop;

$keys = array_keys($series);
$every = (int) max(1, ceil($count / 12));
$labelled = [];
for ($i = 0; $i < $count; $i += $every) {
    $labelled[$i] = true;
}
if ($count > 1 && !isset($labelled[$count - 1])
    && $count - 1 - max(array_keys($labelled)) >= max(2, (int) ceil($every / 2))) {
    $labelled[$count - 1] = true;
}

$chartId = 'c' . substr(sha1($caption), 0, 6);

// Six columns stretched across twelve hundred pixels read as six lonely
// sticks. Give each column a sensible share and let the figure stop there;
// a dense series still fills the full width.
$maxWidth = min(1160, max(360, $padLeft + $count * 84));
?>
<figure class="chart-figure <?= e($styles->maxWidth($maxWidth)) ?>">
  <?php /* A picture, unless its columns lead somewhere: what is inside an img
           does not exist for a screen reader, links included. */ ?>
  <svg class="chart<?= ($showValues ?? false) ? ' chart--values' : '' ?>" viewBox="0 0 <?= $width ?> <?= $height ?>" role="<?= $href === null ? 'img' : 'group' ?>"
       aria-labelledby="<?= $chartId ?>-t" preserveAspectRatio="xMidYMid meet">
    <title id="<?= $chartId ?>-t"><?= e($caption) ?></title>

<?php for ($line = 0; $line <= $lines; $line++): ?>
    <?php $value = $tick * $line; ?>
    <?php $y = $padTop + $plotHeight - ($plotHeight / $lines * $line); ?>
    <line x1="<?= $padLeft ?>" y1="<?= round($y, 1) ?>" x2="<?= $width ?>" y2="<?= round($y, 1) ?>"
          class="chart-grid<?= $line === 0 ? ' chart-grid--zero' : '' ?>" stroke-width="1"></line>
    <text x="<?= $padLeft - 7 ?>" y="<?= round($y + 3.5, 1) ?>" text-anchor="end"
          font-size="10" class="chart-tick"><?= $value ?></text>
<?php endfor; ?>

<?php foreach (array_values($series) as $index => $value): ?>
    <?php
      $barHeight = max(1.5, ($value / $niceMax) * $plotHeight);
      $x = $padLeft + $index * $slot + ($slot - $barWidth) / 2;
      $y = $padTop + $plotHeight - $barHeight;
      $muted = ($partialLast ?? false) && $index === $count - 1;
    ?>
    <?php if ($href !== null): ?>
    <a href="<?= e($href($keys[$index])) ?>" class="chart-link" aria-label="<?= e($keys[$index] . ': ' . $formatter->number($value)) ?>">
    <?php endif; ?>
    <g class="chart-col">
      <rect x="<?= round($padLeft + $index * $slot, 2) ?>" y="<?= $padTop ?>"
            width="<?= round($slot, 2) ?>" height="<?= round($plotHeight + ($href === null ? 0 : $padBottom), 2) ?>"
            fill="transparent" class="chart-hit"></rect>
      <?php if ($value > 0): ?>
      <rect x="<?= round($x, 2) ?>" y="<?= round($y, 2) ?>"
            width="<?= round($barWidth, 2) ?>" height="<?= round($barHeight, 2) ?>"
            rx="2" class="chart-bar<?= $muted ? ' chart-bar--muted' : '' ?>"></rect>
      <text x="<?= round($padLeft + $index * $slot + $slot / 2, 2) ?>" y="<?= round($y - 5, 2) ?>"
            text-anchor="middle" font-size="10" class="chart-value"><?= e($formatter->number($value)) ?></text>
      <?php endif; ?>
      <title><?= e((string) $keys[$index]) ?>: <?= e($formatter->number($value)) ?></title>
      <?php if (isset($labelled[$index])): ?>
      <text x="<?= round($padLeft + $index * $slot + $slot / 2, 2) ?>" y="<?= $height - 8 ?>"
            text-anchor="middle" font-size="10.5" class="chart-label"><?= e((string) $keys[$index]) ?></text>
      <?php endif; ?>
    </g>
    <?php if ($href !== null): ?>
    </a>
    <?php endif; ?>
<?php endforeach; ?>
  </svg>
<?php if (($note ?? '') !== ''): ?>
  <figcaption class="note"><?= e($note) ?></figcaption>
<?php endif; ?>
</figure>
