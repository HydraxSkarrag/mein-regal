<?php
/**
 * The shelf: a grid of covers.
 *
 * @var list<array<string,mixed>> $books
 * @var array<int,string> $authorLines
 * @var array<int,array<string,mixed>> $covers
 */
declare(strict_types=1);
?>
<div class="page-head">
  <h1><?= e($heading) ?></h1>
  <?php /* A filter can narrow the shelf to one book, and "1 Bücher" reads like a fault. */ ?>
  <span class="count"><?= e($total === 1
      ? t('shelf.count.one')
      : t('shelf.count', ['count' => $formatter->number($total)])) ?></span>
</div>

<form class="searchbar" method="get" action="/" role="search">
  <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5"/></svg>
  <label class="visually-hidden" for="q"><?= e(t('shelf.search')) ?></label>
  <input id="q" type="text" name="q" value="<?= e($filters['search'] ?? '') ?>"
         placeholder="<?= e(t('shelf.search')) ?>" autocomplete="off">
  <?php foreach (['status' => $filters['status'] ?? '', 'read' => $filters['read'] ?? '', 'tag' => $filters['tag'] ?? '', 'sort' => $chosenSort] as $keep => $value): ?>
    <?php if ($value !== ''): ?>
  <input type="hidden" name="<?= e($keep) ?>" value="<?= e($value) ?>">
    <?php endif; ?>
  <?php endforeach; ?>
</form>

<?php /* A year of reading is a selection of the read ones, so that chip is the
         lit one - and pressing any of them leaves the year behind. Kept, it
         would make "Ungelesen" an empty shelf and "Alle" a lie. */
  $chosenStatus = ($filters['read'] ?? '') !== '' ? 'read' : ($filters['status'] ?? '');
?>
<div class="chips">
  <a class="chip" href="<?= e($urlFor(['status' => '', 'read' => ''])) ?>"
     aria-current="<?= $chosenStatus === '' ? 'true' : 'false' ?>"><?= e(t('shelf.all')) ?></a>
  <?php foreach ($statusCounts as $status => $count): ?>
  <a class="chip" href="<?= e($urlFor(['status' => $status, 'read' => ''])) ?>"
     aria-current="<?= $chosenStatus === $status ? 'true' : 'false' ?>"><?= e(t('status.' . $status)) ?> <?= e($formatter->number($count)) ?></a>
  <?php endforeach; ?>
</div>

<div class="layout-with-sidebar">
  <?php
    /* Everything the filters need, handed over once. A partial gets what it
       is given and nothing else - which is the whole point of them, and also
       why the first attempt rendered a page that could not call $urlFor. */
    $filterData = compact(
        'filters', 'urlFor', 'hasFilters', 'formatter',
        'tags', 'tagTotal', 'labels', 'labelTotal', 'topAuthors', 'authorTotal',
        'languageCounts', 'seriesList', 'seriesTotal', 'datedCount',
        'coverCounts', 'isbnCounts', 'reviewCounts', 'ratingCounts'
    );
  ?>
  <aside class="sidebar filters">
<?= $view->render('partials.shelf_filters', $filterData) ?>
  </aside>

  <?php /* The same controls on a phone, folded away. The sidebar is beside
           the shelf on a wide screen and simply gone below 900px, which left
           sorting and every facet unreachable there - the shelf had filters
           and the device most used to read it could not touch them. */ ?>
  <details class="filters-drawer filters">
    <summary>
      <span class="filters-drawer-label"><?= e(t('filter.mobile')) ?></span>
      <?php if ($hasFilters): ?><span class="filters-drawer-on"><?= e(t('filter.mobile.on')) ?></span><?php endif; ?>
    </summary>
    <div class="filters-drawer-body">
<?= $view->render('partials.shelf_filters', $filterData) ?>
    </div>
  </details>

  <div>
    <?php if ($books === [] && $shelfIsEmpty): ?>
    <?php /* A new installation is not a search that failed. Telling somebody
             with no books to try a different filter describes a situation
             they are not in and hides the one thing they should do next. */ ?>
    <p class="empty"><?= e(t('shelf.nothing.yet')) ?><br>
      <span class="note"><?= $signedIn
        ? t('shelf.nothing.yet.hint', ['scan' => '<a href="/scan">' . e(t('nav.scan')) . '</a>'])
        : e(t('shelf.nothing.yet.visitor')) ?></span></p>
    <?php elseif ($books === []): ?>
    <p class="empty"><?= e(t('shelf.empty')) ?><br><span class="note"><?= e(t('shelf.empty.hint')) ?></span></p>
    <?php else: ?>
    <ul class="shelf">
      <?php foreach ($books as $book): ?>
      <li class="book">
        <a href="/book/<?= e($book['slug']) ?>">
          <?= $view->render('partials.cover', [
              'book'       => $book,
              'cover'      => $covers[(int) $book['id']] ?? null,
              'authorLine' => $authorLines[(int) $book['id']] ?? '',
              'small'      => true,
          ]) ?>
          <?php if ($book['reading_status'] === 'unread'): ?>
          <span class="badge-unread" title="<?= e(t('status.unread')) ?>"></span>
          <?php endif; ?>
          <p class="book-title"><?= e($book['title']) ?></p>
          <?php if (($authorLines[(int) $book['id']] ?? '') !== ''): ?>
          <p class="book-author"><?= e($authorLines[(int) $book['id']]) ?></p>
          <?php endif; ?>
          <?php
            /* Show whatever the shelf is currently ordered by. Sorting by
               year without the years on show leaves you trusting the order
               rather than reading it. */
            $sortValue = null;
            switch ($filters['sort'] ?? 'recent') {
                case 'year':
                    $sortValue = $book['published_year'] !== null ? (string) $book['published_year'] : null;
                    break;
                case 'rating':
                    /* Drawn rather than written: see partials/stars.php. The
                       number stays beside it, because at grid size four stars
                       and four-and-a-half are one pixel apart. */
                    $parts = App\Core\Formatter::stars($book['rating']);
                    $sortValue = $parts === null ? null : $parts['text'];
                    break;
                case 'read':
                    $sortValue = $book['finished_at'] !== null ? $formatter->date($book['finished_at']) : null;
                    break;
                case 'recent':
                    $sortValue = $formatter->date(substr((string) $book['created_at'], 0, 10));
                    break;
                case 'acquired':
                    $sortValue = $book['acquired_at'] !== null ? $formatter->date($book['acquired_at']) : null;
                    break;
            }
          ?>
          <?php
            /* The stars as well when the shelf is filtered by them.
               "Ab 3 Sternen" holds the threes, the four and a halves and the
               fives, and a grid of covers that does not say which is which
               leaves the filter to be taken on trust - the same reason the
               sort value is shown. Not when sorting by rating, which draws
               them already. */
            $filterStars = ($filters['rating'] ?? '') !== '' && ($filters['sort'] ?? 'recent') !== 'rating'
                ? App\Core\Formatter::stars($book['rating'])
                : null;
          ?>
          <?php if ($filterStars !== null): ?>
          <p class="book-sortvalue book-sortvalue--stars"><?= $view->render('partials.stars', ['rating' => $book['rating'], 'withEmpty' => false]) ?><?= e($filterStars['text']) ?></p>
          <?php endif; ?>
          <?php if ($sortValue !== null && $sortValue !== ''): ?>
          <p class="book-sortvalue<?= ($filters['sort'] ?? '') === 'rating' ? ' book-sortvalue--stars' : '' ?>">
            <?php if (($filters['sort'] ?? '') === 'rating'): ?>
              <?= $view->render('partials.stars', ['rating' => $book['rating'], 'withEmpty' => false]) ?>
            <?php endif; ?><?= e($sortValue) ?></p>
          <?php endif; ?>
        </a>
        <?php if ($signedIn): ?>
        <?php /* Outside the link, because a form inside an anchor is not
                 markup any browser has to make sense of - and because the
                 press must not also open the book.
                 
                 The button says what it will do, not what the book is. That
                 keeps it honest for a book that is being read now or was
                 abandoned: it offers "als gelesen" and does that, rather
                 than pretending the shelf has two states. */ ?>
        <?php $wantsRead = $book['reading_status'] !== 'read'; ?>
        <form class="tile-status" method="post" action="/book/<?= e($book['slug']) ?>/status">
          <?= $csrfField ?>
          <input type="hidden" name="status" value="<?= $wantsRead ? 'read' : 'unread' ?>">
          <input type="hidden" name="back" value="<?= e($backQuery) ?>">
          <button type="submit" title="<?= e($wantsRead ? t('shelf.mark.read') : t('shelf.mark.unread')) ?>">
            <span class="tile-status-mark" aria-hidden="true"><?= $wantsRead ? '✓' : '↺' ?></span>
            <span class="visually-hidden"><?= e($wantsRead ? t('shelf.mark.read') : t('shelf.mark.unread')) ?></span>
          </button>
        </form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($signedIn): ?>
    <script type="application/json" id="shelf-i18n"><?= json_for_script([
        'unread'     => t('status.unread'),
        'markRead'   => t('shelf.mark.read'),
        'markUnread' => t('shelf.mark.unread'),
    ]) ?></script>
    <?php endif; ?>

    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="<?= e(t('page.nav')) ?>">
      <?php if ($page > 1): ?>
      <a class="pager-step" href="<?= e($pageUrl($page - 1)) ?>" rel="prev">&lsaquo; <?= e(t('page.previous')) ?></a>
      <?php else: ?>
      <span class="pager-step is-off">&lsaquo; <?= e(t('page.previous')) ?></span>
      <?php endif; ?>

      <?php foreach ($pageNumbers as $number): ?>
        <?php if ($number === null): ?>
      <span class="pager-gap" aria-hidden="true">…</span>
        <?php elseif ($number === $page): ?>
      <span class="pager-page is-here" aria-current="page"><?= e($formatter->number($number)) ?></span>
        <?php else: ?>
      <a class="pager-page" href="<?= e($pageUrl($number)) ?>"
         aria-label="<?= e(t('page.go', ['number' => $number])) ?>"><?= e($formatter->number($number)) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>

      <?php if ($page < $pages): ?>
      <a class="pager-step" href="<?= e($pageUrl($page + 1)) ?>" rel="next"><?= e(t('page.next')) ?> &rsaquo;</a>
      <?php else: ?>
      <span class="pager-step is-off"><?= e(t('page.next')) ?> &rsaquo;</span>
      <?php endif; ?>
    </nav>
    <?php endif; ?>
    <p class="note center">
      <?= e(t('shelf.range', [
          'from'  => $formatter->number($offset + 1),
          'to'    => $formatter->number($offset + count($books)),
          'total' => $formatter->number($total),
      ])) ?>
    </p>
    <?php endif; ?>
  </div>
</div>
