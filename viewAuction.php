<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
$aid = (int)($_GET['aid'] ?? $_POST['aid'] ?? 0);
$a = $aid ? auction_get($aid) : null;
if (!$a) {
    flash('danger', 'That auction does not exist.');
    redirect('listAuctions.php');
}
if (is_post()) {
    csrf_check();
    if (isset($_POST['buynow'])) {
        $err = auction_buyout($pid, $aid);
        $ok = 'Bought! The items are in your inventory.';
    } else {
        $err = auction_bid($pid, $aid, (int)($_POST['bid'] ?? 0));
        $ok = 'Bid placed. You are the high bidder.';
    }
    flash($err ? 'danger' : 'success', $err ?: $ok);
    redirect($err ? 'viewAuction.php?aid=' . $aid : 'listAuctions.php');
}
$me = player_get($pid);
$item = item_get((int)$a['iid']);
$seller = player_get((int)$a['pid'], false);
$high = (int)$a['highbidder'] ? player_get((int)$a['highbidder'], false) : null;
$open = (int)$a['status'] < 2 && auction_end_time($a) > time();
$min = $high ? (int)$a['bid'] + 1 : (int)$a['bid'];
page_start($item['name']);
?>
<div class="card">
  <div class="row" style="gap:16px"><?= item_art($item, 'lg') ?><div>
    <h1 style="margin:0"><?= item_tag($item, $me) ?> <?= (int)$a['amount'] > 1 ? '<span class="qty">×' . (int)$a['amount'] . '</span>' : '' ?></h1>
    <div class="muted">Sold by <?= e($seller['name'] ?? '?') ?> · <?= $open ? 'ends in ' . e(time_until(auction_end_time($a))) : 'closed' ?></div>
  </div></div>
  <div class="stat-grid" style="margin-top:14px">
    <div class="stat"><div class="k"><?= $high ? 'High bid by ' . e($high['name']) : 'Minimum bid' ?></div><div class="v"><?= icon('silver') ?> <?= number_format((int)$a['bid']) ?></div></div>
    <div class="stat"><div class="k">Buyout</div><div class="v"><?= icon('silver') ?> <?= number_format((int)$a['buyout']) ?></div></div>
  </div>
  <?php if ($open && (int)$a['pid'] !== $pid): ?>
  <form method="post" class="row" style="margin-top:14px">
    <?= csrf_field() ?><input type="hidden" name="aid" value="<?= $aid ?>">
    <input type="number" name="bid" min="<?= $min ?>" max="<?= (int)$a['buyout'] - 1 ?>" value="<?= $min ?>" style="width:160px">
    <button class="btn btn-ghost" name="submit" value="1">Place bid</button>
    <button class="btn" name="buynow" value="1">Buyout for <?= number_format((int)$a['buyout']) ?></button>
  </form>
  <?php elseif ((int)$a['pid'] === $pid): ?><p class="muted" style="margin-top:12px">This is your listing. <a href="manageAuctions.php">Manage it</a>.</p><?php endif; ?>
</div>
<a href="<?= e(isset($_SERVER['HTTP_REFERER']) && str_contains($_SERVER['HTTP_REFERER'], 'listAuctions.php') ? 'listAuctions.php?' . (string)parse_url($_SERVER['HTTP_REFERER'], PHP_URL_QUERY) : 'listAuctions.php') ?>">Back to auctions</a>
<?php page_end();
