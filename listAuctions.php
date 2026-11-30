<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
auctions_settle();
$pid = current_pid();
$me = player_get($pid);

$f = [
    'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60),
    'slot' => (string)($_GET['slot'] ?? ''),
    'rarity' => (string)($_GET['rarity'] ?? ''),
    'max' => (string)($_GET['max'] ?? ''),
    'usable' => !empty($_GET['usable']) ? (int)$me['level'] : 0,
    'sort' => isset(AUCTION_SORTS[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'ending',
];
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 24;
[$rows, $total] = auctions_search($f, $page, $perPage);
$pages = max(1, (int)ceil($total / $perPage));
$filtered = $f['q'] !== '' || $f['slot'] !== '' || $f['rarity'] !== '' || $f['max'] !== '' || $f['usable'];

/** Current URL with some query parameters replaced. */
$url = function (array $set) {
    $q = array_merge($_GET, $set);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return 'listAuctions.php' . ($q ? '?' . http_build_query($q) : '');
};

page_start('Auction House');
?>
<div class="card-head"><h1>Auction House</h1></div>
<?= auction_tabs('browse') ?>

<form class="card ah-filters" method="get" action="listAuctions.php" role="search" data-autosubmit>
  <div class="ah-search">
    <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search items…" aria-label="Search items" autocomplete="off" maxlength="60">
    <button class="btn">Search</button>
  </div>
  <div class="ah-filter-row">
    <label>Type <select name="slot">
      <option value="">Any</option>
      <?php foreach (SLOT_NAMES as $id => $name): if ($id === SLOT_KEY) continue; ?><option value="<?= $id ?>" <?= $f['slot'] === (string)$id ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
    </select></label>
    <label>Rarity <select name="rarity">
      <option value="">Any</option>
      <?php foreach (RARITY_NAMES as $id => $name): ?><option value="<?= $id ?>" <?= $f['rarity'] === (string)$id ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
    </select></label>
    <label>Max buyout <input type="number" name="max" min="1" step="1" value="<?= e($f['max']) ?>" placeholder="any" inputmode="numeric"></label>
    <label>Sort <select name="sort">
      <?php foreach (AUCTION_SORTS as $key => [$label]): ?><option value="<?= e($key) ?>" <?= $f['sort'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
    </select></label>
    <label class="ah-check"><input type="checkbox" name="usable" value="1" <?= $f['usable'] ? 'checked' : '' ?>> Usable at my level</label>
  </div>
</form>

<div class="ah-summary muted small">
  <?= number_format($total) ?> <?= $total === 1 ? 'listing' : 'listings' ?><?= $f['q'] !== '' ? ' matching “' . e($f['q']) . '”' : '' ?>
  <?php if ($filtered): ?> · <a href="listAuctions.php">Clear filters</a><?php endif; ?>
</div>

<?php if (!$rows): ?>
<div class="card muted ah-empty">
  <?php if ($filtered): ?>Nothing matches those filters. <a href="listAuctions.php">Clear filters</a> or try a shorter search.
  <?php else: ?>Nothing is for sale right now. Be the first to <a href="newAuction.php">list something</a>.<?php endif; ?>
</div>
<?php else: ?>
<div class="ah-grid">
  <?php foreach ($rows as $a):
    $item = item_get((int)$a['iid']);
    $mine = (int)$a['pid'] === $pid;
    $winning = (int)$a['highbidder'] === $pid;
    $hasBids = (int)$a['highbidder'] > 0;
    $left = auction_end_time($a) - time();
    $stats = array_filter([
        $item['atkup'] ? icon('atk') . '+' . $item['atkup'] : '',
        $item['defup'] ? icon('def') . '+' . $item['defup'] : '',
        $item['hpup'] ? icon('hp') . '+' . $item['hpup'] : '',
    ]);
    $tooHigh = $item['useaction'] === USE_WEAR && $item['levelreq'] > $me['level'];
  ?>
  <article class="card ah-card <?= rarity_class($item['rarity']) ?><?= $mine ? ' is-mine' : '' ?><?= $winning ? ' is-winning' : '' ?>">
    <div class="ah-card-top">
      <?= item_art($item) ?>
      <div class="ah-card-title">
        <?= item_tag($item, $me) ?><?= (int)$a['amount'] > 1 ? ' <span class="qty">×' . (int)$a['amount'] . '</span>' : '' ?>
        <div class="muted small"><?= $item['rarity'] ? e(rarity_name($item['rarity'])) . ' ' : '' ?><?= e(SLOT_NAMES[$item['slot']] ?? '') ?><?php if ($item['useaction'] === USE_WEAR): ?> · <span class="<?= $tooHigh ? 'ah-req-high' : '' ?>">req Lv <?= (int)$item['levelreq'] ?></span><?php endif; ?></div>
        <?php if ($stats): ?><div class="ah-stats"><?= implode(' ', $stats) ?></div><?php endif; ?>
      </div>
      <?php if ($mine): ?><span class="pill ah-flag">Yours</span><?php elseif ($winning): ?><span class="pill ah-flag ah-flag-win">Winning</span><?php endif; ?>
    </div>
    <div class="ah-prices">
      <div><div class="k"><?= $hasBids ? 'Current bid' : 'Starting bid' ?></div><div class="v"><?= icon('silver') ?> <?= number_format((int)$a['bid']) ?></div></div>
      <div><div class="k">Buyout</div><div class="v"><?= icon('silver') ?> <?= number_format((int)$a['buyout']) ?></div></div>
    </div>
    <div class="ah-meta small">
      <span class="muted">by <?= e($a['seller']) ?></span>
      <span class="<?= $left < 3600 ? 'ah-ending' : 'muted' ?>" title="Ends <?= e(gmdate('j M H:i', auction_end_time($a))) ?> UTC"><?= e(time_until(auction_end_time($a))) ?> left</span>
    </div>
    <div class="ah-actions">
      <?php if ($mine): ?>
        <a class="btn btn-ghost btn-sm" href="manageAuctions.php">Manage</a>
      <?php else: ?>
        <form method="post" action="viewAuction.php" data-confirm="Buy <?= e($item['name']) ?><?= (int)$a['amount'] > 1 ? ' ×' . (int)$a['amount'] : '' ?> for <?= number_format((int)$a['buyout']) ?> silver?">
          <?= csrf_field() ?><input type="hidden" name="aid" value="<?= (int)$a['aid'] ?>">
          <button class="btn btn-sm" name="buynow" value="1" <?= $me['silver'] >= (int)$a['buyout'] ? '' : 'disabled title="Not enough silver"' ?>>Buy now</button>
        </form>
        <a class="btn btn-ghost btn-sm" href="viewAuction.php?aid=<?= (int)$a['aid'] ?>"><?= $winning ? 'Raise bid' : 'Bid' ?></a>
      <?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
</div>

<?php if ($pages > 1): ?>
<nav class="pager" aria-label="Pages">
  <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e($url(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
  <span class="muted small">Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= e($url(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
<?php page_end();
