<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
auctions_settle();
$me = player_get(current_pid());
$rows = auctions_open();
page_start('Auction House');
?>
<div class="card-head"><h1>Auction House</h1><span class="row"><a class="btn btn-sm" href="newAuction.php">Sell an item</a> <a class="btn btn-ghost btn-sm" href="manageAuctions.php">My listings</a></span></div>
<?php if (!$rows): ?><div class="card muted">Nothing is for sale right now. Be the first to <a href="newAuction.php">list something</a>.</div><?php else: ?>
<div class="card table-wrap">
<table class="data">
  <tr><th>Item</th><th class="num">Qty</th><th>Seller</th><th>Ends</th><th class="num">Bid</th><th class="num">Buyout</th><th></th></tr>
  <?php foreach ($rows as $a): ?>
  <tr>
    <td><?= item_tag((int)$a['iid'], $me) ?></td>
    <td class="num"><?= (int)$a['amount'] ?></td>
    <td><?= e($a['seller']) ?></td>
    <td class="muted"><?= e(time_until(auction_end_time($a))) ?></td>
    <td class="num"><?= icon('silver') ?> <?= number_format((int)$a['bid']) ?><?= (int)$a['highbidder'] ? '' : ' <span class="muted small">min</span>' ?></td>
    <td class="num"><?= icon('silver') ?> <?= number_format((int)$a['buyout']) ?></td>
    <td><a class="btn btn-ghost btn-sm" href="viewAuction.php?aid=<?= (int)$a['aid'] ?>">View</a></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php endif; ?>
<?php page_end();
