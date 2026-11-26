<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();

if (is_post()) {
    csrf_check();
    $err = forge_item($pid, (int)($_POST['forge'] ?? 0));
    if ($err) {
        flash('danger', $err);
    } else {
        foreach (take_log() as $l) flash('success', strip_tags($l['html']));
    }
    redirect('crates.php#forge');
}

$me = player_get($pid, false);
$keys = inventory_count($pid, item_id_by_key('key_cache'));
$crates = [];
foreach (CRATE_TIERS as $tier => $def) {
    $item = item_by_key($def['key']);
    if ($item) {
        $crates[$tier] = ['item' => $item, 'count' => inventory_count($pid, $item['id'])];
    }
}
$haveAny = array_sum(array_column($crates, 'count')) > 0;
$pulls = recent_big_pulls(12);
page_start('Crates');
?>
<div class="card-head"><h1>Crates</h1><span class="row"><span class="pill"><?= icon('key') ?> <b data-keys="<?= $keys ?>"><?= $keys ?></b> keys</span> <a class="btn btn-sm" href="shop.php">Buy keys</a></span></div>
<p class="muted">Crates drop from hunting and raids. Every crate needs one Cache Key. Each opening gives one pet or trinket; odds are listed below and a Legendary or better is guaranteed within <?= PITY_THRESHOLD ?> openings.</p>

<div class="card" data-crate-opener data-csrf="<?= e(csrf_token()) ?>">
  <div class="reel"><div class="reel-track"></div><div class="reel-empty">Pick a crate to open</div></div>
  <div class="reel-result"></div>
  <div class="crate-buttons">
    <?php foreach ($crates as $tier => $c): $it = $c['item']; ?>
    <button type="button" class="crate-btn <?= rarity_class($it['rarity']) ?> <?= $c['count'] ? '' : 'is-empty' ?>" data-open-crate="<?= $it['id'] ?>" <?= $c['count'] && $keys ? '' : 'disabled' ?>>
      <?= item_art($it) ?>
      <span class="name"><?= e($it['name']) ?></span>
      <span class="count">You have <b data-count="<?= $c['count'] ?>"><?= $c['count'] ?></b></span>
      <span class="odds"><?php foreach (CRATE_TIERS[$tier]['odds'] as $r => $pct): ?><span class="<?= rarity_class($r) ?>" title="<?= e(rarity_name($r)) ?>"><?= rtrim(rtrim(number_format($pct, 2), '0'), '.') ?>%</span><?php endforeach; ?></span>
    </button>
    <?php endforeach; ?>
  </div>
  <div class="pity" style="margin-top:14px">
    <span class="small muted">Pity</span>
    <div class="bar bar-xp"><span class="bar-fill" style="width:<?= (int)round($me['crate_pity'] / PITY_THRESHOLD * 100) ?>%"></span><span class="bar-text"><span data-pity><?= $me['crate_pity'] ?></span> / <?= PITY_THRESHOLD ?></span></div>
  </div>
  <?php if (!$haveAny): ?><p class="muted small" style="margin-top:10px">You have no crates. Hunt for them, or buy a Gilded Cache in the <a href="shop.php">shop</a>.</p><?php elseif (!$keys): ?><p class="muted small" style="margin-top:10px">You need a key. <a href="shop.php">Buy keys with gold</a>.</p><?php endif; ?>
</div>

<div class="grid-2">
  <div class="card">
    <h2>What is inside</h2>
    <p class="muted small">Odds shown per crate are for Uncommon / Rare / Epic / Legendary / Mythic. Higher tiers hold everything the lower tiers do, plus their own exclusives.</p>
    <?php foreach ($crates as $tier => $c): $pool = crate_pool($tier); $top = array_filter($pool, fn($i) => $i['rarity'] >= 5 && $i['crate_tier'] === $tier); ?>
    <h3 class="<?= rarity_class($c['item']['rarity']) ?>" style="color:var(--rc)"><?= e($c['item']['name']) ?> <span class="muted small" style="font-family:var(--font)"><?= count($pool) ?> possible items</span></h3>
    <div class="pool-list"><?php foreach ($top as $i) echo item_tag($i); ?></div>
    <?php endforeach; ?>
  </div>
  <div class="card">
    <h2>Recent big pulls</h2>
    <?php if (!$pulls): ?><p class="muted">No Legendary pulls yet. Be the first.</p><?php else: ?>
    <div class="showcase"><?php foreach ($pulls as $p): ?><div class="pull <?= rarity_class((int)$p['rarity']) ?>"><b><?= e($p['player']) ?></b> pulled <?= item_tag((int)$p['item_id']) ?><div class="muted small"><?= e(time_ago(strtotime($p['created_at']))) ?></div></div><?php endforeach; ?></div>
    <?php endif; ?>
  </div>
</div>

<div class="card" id="forge">
  <div class="card-head"><h2>The Forge</h2><span class="pill"><?= icon('dust') ?> <?= number_format($me['dust']) ?> dust</span></div>
  <p class="muted small">Salvage unwanted gear, pets and trinkets from your inventory into dust, then forge the exact Legendary (<?= number_format(FORGE_COST[5]) ?> dust) or Mythic (<?= number_format(FORGE_COST[6]) ?> dust) you want.</p>
  <div class="grid">
    <?php foreach (forge_pool() as $it): $cost = FORGE_COST[$it['rarity']]; ?>
    <?= item_card($it, null, action_form('crates.php', ['forge' => $it['id']], icon('dust') . ' Forge for ' . number_format($cost), 'btn btn-sm' . ($me['dust'] >= $cost ? '' : ' btn-ghost'), 'Spend ' . number_format($cost) . ' dust on ' . $it['name'] . '?')) ?>
    <?php endforeach; ?>
  </div>
</div>
<?php page_end();
