<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$me = player_get(current_pid());
$eid = (int)($_GET['eid'] ?? $_POST['eid'] ?? 0);
$target = $eid ? player_get($eid) : null;
if (!$target) {
    flash('danger', 'No such player.');
    redirect('rankings.php');
}
if (is_post()) {
    csrf_check();
    pvp_attack($me['pid'], $target['pid']);
    stash_log('pvp');
    redirect('fight.php?eid=' . $target['pid']);
}
$log = unstash_log('pvp');
$me = player_get($me['pid']);
$target = player_get($target['pid']);
$why = pvp_can_attack($me, $target);
page_start('Attack ' . $target['name']);
?>
<h1>Blood Ranks</h1>
<?= render_log($log) ?>
<div class="grid-2">
  <div class="card">
    <div class="row"><?= sigil($me['name'], 1, 'lg') ?><div><h2 style="margin:0"><?= e($me['name']) ?></h2><div class="muted">Level <?= $me['level'] ?> · Rating <?= number_format($me['rating']) ?></div></div></div>
    <div class="stat-grid" style="margin-top:10px">
      <div class="stat"><div class="k"><?= icon('hp') ?> HP</div><div class="v"><?= $me['hp'] ?><small>/<?= $me['maxhp'] ?></small></div></div>
      <div class="stat"><div class="k"><?= icon('atk') ?> Atk</div><div class="v"><?= $me['atk'] ?></div></div>
      <div class="stat"><div class="k"><?= icon('def') ?> Def</div><div class="v"><?= $me['def'] ?></div></div>
    </div>
  </div>
  <div class="card">
    <div class="row"><?= sigil($target['name'], 1, 'lg') ?><div><h2 style="margin:0"><a href="player.php?pid=<?= $target['pid'] ?>"><?= e($target['name']) ?></a></h2><div class="muted">Level <?= $target['level'] ?> · Rating <?= number_format($target['rating']) ?></div></div></div>
    <div class="stat-grid" style="margin-top:10px">
      <div class="stat"><div class="k"><?= icon('hp') ?> HP</div><div class="v"><?= $target['hp'] ?><small>/<?= $target['maxhp'] ?></small></div></div>
      <div class="stat"><div class="k"><?= icon('atk') ?> Atk</div><div class="v"><?= $target['atk'] ?></div></div>
      <div class="stat"><div class="k"><?= icon('def') ?> Def</div><div class="v"><?= $target['def'] ?> <small>+20% defending</small></div></div>
    </div>
  </div>
</div>
<div class="card center">
  <?php if ($why): ?><p class="muted"><?= $why ?></p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="eid" value="<?= $target['pid'] ?>">
    <button class="btn btn-danger btn-lg" <?= $why ? 'disabled' : '' ?>><?= icon('skull') ?> Attack (<?= ENERGY_PVP ?> energy)</button>
  </form>
  <p class="muted small" style="margin-top:10px">Win: take <?= (int)(PVP_PILLAGE_PCT * 100) ?>% of their silver and gain rating. Lose: they take <?= (int)(PVP_PILLAGE_PCT * 100) ?>% of yours.</p>
  <a href="rankings.php">Back to rankings</a>
</div>
<?php page_end();
