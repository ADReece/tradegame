<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
$tab = in_array($_GET['tab'] ?? '', ['gold', 'merchant', 'buy'], true) ? $_GET['tab'] : 'gold';

if (is_post()) {
    csrf_check();
    $err = null;
    if (isset($_POST['gold_item'])) {
        $err = buy_with_gold($pid, (string)$_POST['gold_item'], (int)($_POST['qty'] ?? 1));
    } elseif (isset($_POST['silver_item'])) {
        $err = buy_with_silver($pid, (string)$_POST['silver_item'], (int)($_POST['qty'] ?? 1));
        $tab = 'merchant';
    } elseif (isset($_POST['package'])) {
        if (!stripe_enabled()) {
            $err = 'Card payments are not set up on this server yet.';
        } else {
            try {
                redirect(gold_checkout($pid, (string)$_POST['package']));
            } catch (Throwable $e) {
                error_log('checkout: ' . $e->getMessage());
                $err = 'Could not start the payment. Please try again later.';
            }
        }
        $tab = 'buy';
    }
    if ($err) {
        flash('danger', $err);
    } else {
        foreach (take_log() as $l) flash('success', strip_tags($l['html']));
    }
    redirect('shop.php?tab=' . $tab);
}
if (isset($_GET['paid'])) flash('success', 'Thank you! Your gold will appear within a minute, once the payment is confirmed.');
if (isset($_GET['cancelled'])) flash('info', 'Payment cancelled. Nothing was charged.');

$me = player_get($pid, false);
page_start('Shop');
?>
<div class="card-head"><h1>Shop</h1><span class="row"><span class="pill"><?= icon('gold') ?> <?= number_format($me['gold']) ?></span><span class="pill"><?= icon('silver') ?> <?= number_format($me['silver']) ?></span></span></div>
<div class="tabs">
  <a href="shop.php?tab=gold" class="<?= $tab === 'gold' ? 'active' : '' ?>"><?= icon('key') ?> Gold shop</a>
  <a href="shop.php?tab=merchant" class="<?= $tab === 'merchant' ? 'active' : '' ?>"><?= icon('potion') ?> Merchant</a>
  <a href="shop.php?tab=buy" class="<?= $tab === 'buy' ? 'active' : '' ?>"><?= icon('gold') ?> Buy gold</a>
</div>

<?php if ($tab === 'gold'): ?>
<p class="muted">Spend gold on Cache Keys, the shop-only Gilded Cache (the best odds of any crate) and energy potions. Gold comes from the daily reward, raids, or the Buy gold tab.</p>
<div class="grid">
  <?php foreach (GOLD_PRICES as $key => $bundles): $it = item_by_key($key); if (!$it) continue; foreach ($bundles as $qty => $cost): ?>
  <div class="card item-card <?= rarity_class($it['rarity']) ?>">
    <div class="item-card-top"><?= item_art($it) ?><div class="item-card-title"><?= item_tag($it) ?> <span class="qty">×<?= $qty ?></span><div class="muted small"><?= !empty($it['effects']['energy']) ? 'Restores ' . (int)$it['effects']['energy'] . ' energy. ' : '' ?><?= e($it['description'] ?? '') ?></div></div></div>
    <div class="item-card-actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="gold_item" value="<?= e($key) ?>"><input type="hidden" name="qty" value="<?= $qty ?>"><button class="btn btn-sm" <?= $me['gold'] >= $cost ? '' : 'disabled' ?>><?= icon('gold') ?> <?= number_format($cost) ?></button></form><?php if ($qty > 1): ?><span class="small muted" style="align-self:center">save <?= (int)round(100 - $cost / ($bundles[1] * $qty) * 100) ?>%</span><?php endif; ?></div>
  </div>
  <?php endforeach; endforeach; ?>
</div>

<?php elseif ($tab === 'merchant'): ?>
<p class="muted">The merchant sells health potions for silver. Energy potions are sold for gold in the <a href="shop.php?tab=gold">Gold shop</a>. Both are also found while hunting.</p>
<div class="grid">
  <?php foreach (merchant_stock() as $s): $it = item_by_key($s['key']); if (!$it) continue; ?>
  <div class="card item-card <?= rarity_class($it['rarity']) ?>">
    <div class="item-card-top"><?= item_art($it) ?><div class="item-card-title"><?= item_tag($it) ?><div class="muted small"><?= e(implode(', ', array_map(fn($k, $v) => match ($k) { 'hp_pct' => 'restores ' . $v . '% HP', 'energy' => 'restores ' . $v . ' energy', default => '' }, array_keys($it['effects']), $it['effects']))) ?></div></div></div>
    <div class="item-card-actions"><form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="silver_item" value="<?= e($s['key']) ?>"><input type="number" name="qty" value="1" min="1" max="50" style="width:70px"><button class="btn btn-sm" <?= $me['silver'] >= $s['price'] ? '' : 'disabled' ?>><?= icon('silver') ?> <?= number_format($s['price']) ?> each</button></form></div>
  </div>
  <?php endforeach; ?>
</div>

<?php else: ?>
<p class="muted">Gold is optional. Everything in crates can also be found by hunting and raiding, or forged from dust. Purchases are one-off, with no subscription.</p>
<?php if (!stripe_enabled()): ?><div class="flash flash-warning">Card payments are not configured on this server. Add Stripe keys to <code>includes/config.php</code> to enable them.</div><?php endif; ?>
<div class="grid">
  <?php foreach (GOLD_PACKAGES as $key => $pkg): ?>
  <div class="card pack" style="margin:0">
    <div class="muted small"><?= e($pkg['label']) ?></div>
    <div class="gold-amt"><?= icon('gold') ?> <?= number_format($pkg['gold']) ?></div>
    <?php if (!empty($pkg['bonus'])): ?><div class="bonus"><?= e($pkg['bonus']) ?> bonus</div><?php endif; ?>
    <form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="package" value="<?= e($key) ?>"><button class="btn btn-block" <?= stripe_enabled() ? '' : 'disabled' ?>>£<?= number_format($pkg['price'] / 100, 2) ?></button></form>
  </div>
  <?php endforeach; ?>
</div>
<p class="muted small" style="margin-top:14px">Crate odds are published on the crates page. Gold has no cash value and cannot be refunded once spent.</p>
<?php endif; ?>
<?php page_end();
