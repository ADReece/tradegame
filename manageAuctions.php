<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
if (is_post()) {
    csrf_check();
    $err = auction_cancel($pid, (int)$_POST['cancel']);
    flash($err ? 'danger' : 'success', $err ?: 'Listing cancelled and the items returned.');
    redirect('manageAuctions.php');
}
auctions_settle();
$rows = auctions_open($pid);
$sold = db_all('SELECT a.*, i.name AS item_name FROM auctions a JOIN items i ON i.id = a.iid WHERE a.pid = ? AND a.status >= 3 ORDER BY a.date DESC LIMIT 15', [$pid]);
page_start('My listings');
?>
<div class="card-head"><h1>My listings</h1><a class="btn btn-sm" href="newAuction.php">Sell an item</a></div>
<div class="card table-wrap">
<?php if (!$rows): ?><p class="muted">You have no open listings.</p><?php else: ?>
<table class="data">
  <tr><th>Item</th><th class="num">Qty</th><th>Ends</th><th class="num">Bid</th><th class="num">Buyout</th><th></th></tr>
  <?php foreach ($rows as $a): ?>
  <tr><td><?= item_tag((int)$a['iid']) ?></td><td class="num"><?= (int)$a['amount'] ?></td><td class="muted"><?= e(time_until(auction_end_time($a))) ?></td>
    <td class="num"><?= number_format((int)$a['bid']) ?><?= (int)$a['highbidder'] ? ' <span class="badge r2">bid</span>' : '' ?></td><td class="num"><?= number_format((int)$a['buyout']) ?></td>
    <td><?= (int)$a['highbidder'] ? '' : action_form('manageAuctions.php', ['cancel' => $a['aid']], 'Cancel', 'btn btn-ghost btn-sm') ?></td></tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<?php if ($sold): ?>
<h2>Recent history</h2>
<div class="card table-wrap"><table class="data">
  <tr><th>Item</th><th class="num">Qty</th><th>Outcome</th><th class="num">Price</th></tr>
  <?php foreach ($sold as $a): ?>
  <tr><td><?= item_tag((int)$a['iid']) ?></td><td class="num"><?= (int)$a['amount'] ?></td><td><?= (int)$a['status'] === 3 ? '<span class="badge r2">Sold</span>' : '<span class="pill">Expired</span>' ?></td><td class="num"><?= (int)$a['status'] === 3 ? number_format((int)$a['bid'] > (int)$a['buyout'] ? (int)$a['bid'] : max((int)$a['bid'], 0)) : '—' ?></td></tr>
  <?php endforeach; ?>
</table></div>
<?php endif; ?>
<?php page_end();
