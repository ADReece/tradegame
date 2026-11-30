<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$me = player_get(current_pid());
$rows = db_all('SELECT pid, name, level, rating, def, silver, shield_expires, is_bot FROM players ORDER BY rating DESC, silver DESC LIMIT 200');
page_start('Blood Ranks');
?>
<div class="card-head"><h1>Blood Ranks</h1><a class="btn btn-ghost btn-sm" href="attackLog.php">Attack log</a></div>
<p class="muted">Attack anyone within <?= PVP_LEVEL_RANGE ?> levels of you for <?= ENERGY_PVP ?> energy. Shielded players were beaten in the last hour.</p>
<div class="card table-wrap">
<table class="data">
  <tr><th>#</th><th>Player</th><th class="num">Rating</th><th class="num">Level</th><th class="num">Def</th><th class="num">Silver</th><th></th></tr>
  <?php foreach ($rows as $i => $r): $sh = $r['shield_expires'] !== null && (int)$r['shield_expires'] > time(); $inRange = abs((int)$r['level'] - $me['level']) <= PVP_LEVEL_RANGE; ?>
  <tr class="<?= (int)$r['pid'] === $me['pid'] ? 'my-row' : '' ?>">
    <td class="muted"><?= $i + 1 ?></td>
    <td><a href="player.php?pid=<?= (int)$r['pid'] ?>"><?= sigil($r['name']) ?> <?= e($r['name']) ?></a> <?= $sh ? '<span class="shielded" title="Shielded">' . icon('def') . '</span>' : '' ?></td>
    <td class="num"><?= number_format((int)$r['rating']) ?></td>
    <td class="num"><?= (int)$r['level'] ?></td>
    <td class="num"><?= (int)$r['def'] ?></td>
    <td class="num"><?= number_format((int)$r['silver']) ?></td>
    <td><?php if ((int)$r['pid'] !== $me['pid'] && $inRange && !$sh): ?><a class="btn btn-danger btn-sm" href="fight.php?eid=<?= (int)$r['pid'] ?>">Attack</a><?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php page_end();
