<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_logged_in() && is_post() && isset($_POST['daily'])) {
    csrf_check();
    if (claim_daily(current_pid())) {
        flash('success', 'Daily reward claimed: ' . DAILY_GOLD . ' gold and some silver.');
    } else {
        flash('info', 'You have already claimed today\'s reward.');
    }
    redirect('index.php');
}

page_start(is_logged_in() ? 'Home' : 'Welcome');
$me = is_logged_in() ? player_get(current_pid()) : null;
?>
<?php if (!$me): ?>
<div class="card hero">
  <h1>Hunt. Loot. Pillage.</h1>
  <p>tradeGame is a quick-session browser RPG. Spend your energy hunting creatures for silver, gear and experience, train with the Sensei, then take what you want from other players in the Blood Ranks.</p>
  <p class="row"><a class="btn btn-lg" href="register.php">Create a character</a> <a class="btn btn-ghost btn-lg" href="login.php">Log in</a></p>
</div>
<div class="features">
  <div class="card"><?= icon('sword') ?><h3>Hunting</h3><p class="muted">Creatures from Rats to Void Leviathans across a dozen zones, scaled past level 100. Rarer creatures carry rarer loot.</p></div>
  <div class="card"><?= icon('crate') ?><h3>Crates and trinkets</h3><p class="muted">Crates drop in the wild. Open them for pets and trinkets with game-changing effects, with published odds and a pity guarantee.</p></div>
  <div class="card"><?= icon('skull') ?><h3>Blood Ranks</h3><p class="muted">Attack other players within five levels. Win silver and rating, or lose both.</p></div>
  <div class="card"><?= icon('boss') ?><h3>World raids</h3><p class="muted">A server-wide boss every few days. Top damage dealers take home the best crates.</p></div>
</div>
<?php else: ?>
<div class="card hero">
  <div class="card-head"><h1>Welcome back, <?= e($me['name']) ?></h1><span class="pill">v<?= e(APP_VERSION) ?></span></div>
  <div class="row">
    <?php if (daily_available($me)): ?>
    <form method="post"><?= csrf_field() ?><button class="btn" name="daily" value="1"><?= icon('gold') ?> Claim daily reward</button></form>
    <?php else: ?>
    <span class="pill">Daily reward claimed. Come back tomorrow.</span>
    <?php endif; ?>
    <a class="btn btn-ghost" href="hunt.php"><?= icon('sword') ?> Go hunting</a>
    <a class="btn btn-ghost" href="crates.php"><?= icon('crate') ?> Open crates</a>
  </div>
</div>
<div class="grid-2">
  <div class="card">
    <h2>Your standing</h2>
    <div class="stat-grid">
      <div class="stat"><div class="k">Level</div><div class="v"><?= $me['level'] ?> <small><?= number_format($me['exp']) ?>/<?= number_format($me['reqxp']) ?> xp</small></div></div>
      <div class="stat"><div class="k">Rating</div><div class="v"><?= number_format($me['rating']) ?></div></div>
      <div class="stat"><div class="k">Attack</div><div class="v"><?= $me['atk'] ?> <small>base <?= $me['base_atk'] ?></small></div></div>
      <div class="stat"><div class="k">Defence</div><div class="v"><?= $me['def'] ?> <small>base <?= $me['base_def'] ?></small></div></div>
    </div>
    <?php if ($me['is_shielded']): ?><p class="shielded small" style="margin-top:10px"><?= icon('def') ?> Shielded from attacks for <?= e(time_until((int)$me['shield_expires'])) ?>.</p><?php endif; ?>
  </div>
  <div class="card">
    <h2>How to play</h2>
    <ul class="muted small" style="padding-left:18px;margin:0">
      <li><b>Hunt</b> costs <?= ENERGY_SEARCH ?> energy to search and <?= ENERGY_HUNT_WIN ?> to fight. Losing costs <?= ENERGY_HUNT_LOSS ?>. Energy and health come back over time.</li>
      <li>Tap any item or creature name to see its stats. Equip gear from your <a href="inventory.php">inventory</a>.</li>
      <li>Creatures sometimes drop <b>crates</b>. Keys from the <a href="shop.php">shop</a> open them for pets and trinkets.</li>
      <li><b>Blood Ranks</b> cost <?= ENERGY_PVP ?> energy. Winners take <?= (int)(PVP_PILLAGE_PCT * 100) ?>% of the loser's silver. Beaten players are shielded for an hour.</li>
      <li>Spend silver with the Sensei in <a href="training.php">Training</a> to raise your base stats.</li>
    </ul>
  </div>
</div>
<?php
$pulls = recent_big_pulls(6);
if ($pulls): ?>
<div class="card">
  <h2>Recent legendary pulls</h2>
  <div class="showcase">
    <?php foreach ($pulls as $p): ?>
    <div class="pull <?= rarity_class((int)$p['rarity']) ?>"><b><?= e($p['player']) ?></b> pulled <?= item_tag((int)$p['item_id']) ?><div class="muted small"><?= e(time_ago(strtotime($p['created_at']))) ?></div></div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php page_end();
