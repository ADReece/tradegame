<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$me = player_get(current_pid());
$pid = isset($_GET['pid']) ? (int)$_GET['pid'] : $me['pid'];
$p = player_get($pid);
if (!$p) {
    flash('danger', 'No such player.');
    redirect('rankings.php');
}
$isMe = $p['pid'] === $me['pid'];
page_start($isMe ? 'Your character' : $p['name']);
$slotsToShow = [SLOT_WEAPON, SLOT_SHIELD, SLOT_ARMOUR, SLOT_PET, SLOT_TRINKET];
?>
<div class="card">
  <div class="row" style="gap:16px">
    <?= sigil($p['name'], 1, 'lg') ?>
    <div style="flex:1;min-width:200px">
      <h1 style="margin:0"><?= e($p['name']) ?> <?php if (is_shielded($p)): ?><span class="pill shielded"><?= icon('def') ?> shielded <?= e(time_until((int)$p['shield_expires'])) ?></span><?php endif; ?></h1>
      <div class="muted">Level <?= $p['level'] ?> · Rating <?= number_format($p['rating']) ?><?= $p['is_bot'] ? ' · <span class="pill">wanderer</span>' : '' ?><?= !empty($p['last_seen']) ? ' · seen ' . e(time_ago((int)$p['last_seen'])) : '' ?></div>
      <div class="stack" style="margin-top:8px;max-width:420px">
        <?= stat_bar($p['hp'], $p['maxhp'], 'hp', 'Health') ?>
        <?php if ($isMe): ?><?= stat_bar($p['energy'], $p['maxenergy'], 'energy', 'Energy') ?><?= stat_bar($p['exp'], max(1, $p['reqxp']), 'xp', 'Experience') ?><?php endif; ?>
      </div>
    </div>
    <?php if (!$isMe): ?>
    <div><a class="btn btn-danger" href="fight.php?eid=<?= $p['pid'] ?>"><?= icon('skull') ?> Attack</a></div>
    <?php endif; ?>
  </div>
</div>
<div class="grid-2">
  <div class="card">
    <h2>Stats</h2>
    <div class="stat-grid">
      <div class="stat"><div class="k"><?= icon('atk') ?> Attack</div><div class="v"><?= $p['atk'] ?> <small>base <?= $p['base_atk'] ?></small></div></div>
      <div class="stat"><div class="k"><?= icon('def') ?> Defence</div><div class="v"><?= $p['def'] ?> <small>base <?= $p['base_def'] ?></small></div></div>
      <div class="stat"><div class="k"><?= icon('hp') ?> Max HP</div><div class="v"><?= number_format($p['maxhp']) ?> <small>base <?= $p['base_maxhp'] ?></small></div></div>
      <?php if ($isMe): ?><div class="stat"><div class="k"><?= icon('energy') ?> Max energy</div><div class="v"><?= $p['maxenergy'] ?></div></div>
      <div class="stat"><div class="k"><?= icon('silver') ?> Silver</div><div class="v"><?= number_format($p['silver']) ?></div></div>
      <div class="stat"><div class="k"><?= icon('gold') ?> Gold</div><div class="v"><?= number_format($p['gold']) ?></div></div><?php endif; ?>
    </div>
    <?php $fx = effect_lines($p['effects']); if ($fx): ?>
    <h3 style="margin-top:14px">Active effects</h3>
    <div class="fx"><?= implode('<br>', array_map('e', $fx)) ?></div>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-head"><h2>Equipment</h2><?php if ($isMe): ?><a class="btn btn-ghost btn-sm" href="inventory.php">Inventory</a><?php endif; ?></div>
    <div class="slots">
      <?php foreach ($slotsToShow as $slot): $it = $p['gear'][$slot] ?? null; ?>
      <div class="slot <?= $it ? 'filled ' . rarity_class($it['rarity']) : '' ?>">
        <?php if ($it): ?><?= item_art($it) ?><div><div class="k"><?= e(SLOT_NAMES[$slot]) ?></div><?= item_tag($it, $me) ?>
          <?php if ($isMe): ?><div><?= action_form('inventory.php', ['unequip' => $slot], 'Unequip', 'btn btn-ghost btn-sm') ?></div><?php endif; ?></div>
        <?php else: ?><span class="art r0"><?= icon(match ($slot) { SLOT_WEAPON => 'sword', SLOT_SHIELD => 'shield', SLOT_ARMOUR => 'armour', SLOT_PET => 'pet', default => 'trinket' }, 'glyph') ?></span><div><div class="k"><?= e(SLOT_NAMES[$slot]) ?></div><span class="empty">Empty</span></div><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php page_end();
