<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
if (is_post()) {
    csrf_check();
    raid_attack($pid);
    stash_log('raid');
    redirect('raid.php');
}
$log = unstash_log('raid');
$raid = raid_current();
$me = player_get($pid);
page_start('World raid');
?>
<h1>World raid</h1>
<?= render_log($log) ?>
<?php if (!$raid): $last = db_row("SELECT * FROM raids ORDER BY id DESC LIMIT 1"); ?>
<div class="card muted">The last boss was <?= $last && $last['status'] === 'slain' ? 'slain' : 'driven off' ?>. A new one will appear within the hour.</div>
<?php else: $boss = enemy_get((int)$raid['boss_eid']); $board = raid_leaderboard((int)$raid['id']); $mine = db_row('SELECT * FROM raid_damage WHERE raid_id = ? AND pid = ?', [(int)$raid['id'], $pid]); ?>
<div class="card">
  <?= enemy_card($boss, '<div class="muted small">Ends in ' . e(time_until(strtotime($raid['ends_at']))) . '</div>') ?>
  <?= stat_bar((int)$raid['hp'], (int)$raid['max_hp'], 'boss', 'Boss health') ?>
  <form method="post" class="row" style="margin-top:14px">
    <?= csrf_field() ?>
    <button class="btn btn-danger btn-lg" <?= $me['energy'] < ENERGY_RAID || $me['hp'] <= 0 ? 'disabled' : '' ?>><?= icon('boss') ?> Strike (<?= ENERGY_RAID ?> energy)</button>
    <span class="muted small">Three blows at 150% damage. The boss hits back once. Top damage wins a Gilded Cache; everyone who takes part gets silver, XP and a crate.</span>
  </form>
</div>
<div class="grid-2">
  <div class="card"><h2>Your contribution</h2><?php if ($mine): ?><div class="v" style="font-size:1.6rem;font-weight:800"><?= number_format((int)$mine['dmg']) ?> <small class="muted" style="font-size:.6em">damage in <?= (int)$mine['hits'] ?> strikes</small></div><?php else: ?><p class="muted">You have not struck this boss yet.</p><?php endif; ?></div>
  <div class="card"><h2>Leaderboard</h2>
    <?php if (!$board): ?><p class="muted">Nobody has struck yet.</p><?php else: ?>
    <table class="data"><?php foreach ($board as $i => $b): ?><tr class="<?= (int)$b['pid'] === $pid ? 'my-row' : '' ?>"><td class="muted"><?= $i + 1 ?></td><td><?= e($b['name']) ?></td><td class="num"><?= number_format((int)$b['dmg']) ?></td></tr><?php endforeach; ?></table>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php page_end();
