<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
if (is_post()) {
    csrf_check();
    $err = auction_post($pid, (int)$_POST['item'], (int)$_POST['quant'], (int)$_POST['duration'], (int)$_POST['bid'], (int)$_POST['buy']);
    if ($err) {
        flash('danger', $err);
        redirect('newAuction.php?item=' . (int)$_POST['item']);
    }
    flash('success', 'Listed. The auctioneer took a ' . (int)(AUCTION_FEE_PCT * 100) . '% fee.');
    redirect('manageAuctions.php');
}
$items = array_values(array_filter(inventory_list($pid), fn($i) => $i['slot'] !== SLOT_KEY));
$selected = (int)($_GET['item'] ?? 0);
page_start('Sell an item');
?>
<div class="card-head"><h1>Auction House</h1></div>
<?= auction_tabs('sell') ?>
<div class="card form-narrow">
  <h2>Sell an item</h2>
  <?php if (!$items): ?><p class="muted">You have nothing to sell.</p><?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="field"><label>Item</label><select name="item" required>
      <?php foreach ($items as $it): ?><option value="<?= $it['id'] ?>" <?= $it['id'] === $selected ? 'selected' : '' ?>><?= e($it['name']) ?> (<?= $it['amount'] ?>)</option><?php endforeach; ?>
    </select></div>
    <div class="field"><label>Quantity</label><input type="number" name="quant" value="1" min="1" required></div>
    <div class="field"><label>Starting bid (silver)</label><input type="number" name="bid" min="1" required></div>
    <div class="field"><label>Buyout (silver)</label><input type="number" name="buy" min="2" required></div>
    <div class="field"><label>Duration</label><select name="duration"><option value="6">6 hours</option><option value="12">12 hours</option><option value="24" selected>24 hours</option><option value="48">48 hours</option></select></div>
    <p class="muted small">The auctioneer charges <?= (int)(AUCTION_FEE_PCT * 100) ?>% of the buyout up front.</p>
    <button class="btn btn-block">Post listing</button>
  </form>
  <?php endif; ?>
</div>
<?php page_end();
