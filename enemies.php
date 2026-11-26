<?php
require __DIR__ . '/includes/bootstrap.php';
$zone = trim((string)($_GET['zone'] ?? ''));
$zones = array_column(db_all('SELECT zone, MIN(level) lo FROM enemies WHERE zone IS NOT NULL GROUP BY zone ORDER BY lo'), 'zone');
$rows = $zone
    ? db_all('SELECT * FROM enemies WHERE zone = ? ORDER BY level, rarity', [$zone])
    : db_all('SELECT * FROM enemies ORDER BY level, rarity');
page_start('Bestiary');
?>
<h1>Bestiary</h1>
<div class="tabs"><a href="enemies.php" class="<?= $zone === '' ? 'active' : '' ?>">All</a><?php foreach ($zones as $z): ?><a href="enemies.php?zone=<?= e(urlencode($z)) ?>" class="<?= $zone === $z ? 'active' : '' ?>"><?= e($z) ?></a><?php endforeach; ?></div>
<div class="card table-wrap">
<table class="data">
  <tr><th>Creature</th><th>Zone</th><th class="num">Level</th><th class="num">HP</th><th class="num">Atk</th><th class="num">Def</th><th class="num">XP</th></tr>
  <?php foreach ($rows as $e): $e = enemy_get((int)$e['eid']); ?>
  <tr><td><?= enemy_tag($e) ?> <?= $e['is_boss'] ? '<span class="badge r6">boss</span>' : '' ?></td><td class="muted"><?= e($e['zone'] ?? '') ?></td><td class="num"><?= $e['level'] ?></td><td class="num"><?= number_format($e['hp']) ?></td><td class="num"><?= $e['atk'] ?></td><td class="num"><?= $e['def'] ?></td><td class="num"><?= number_format(enemy_xp($e)) ?></td></tr>
  <?php endforeach; ?>
</table>
</div>
<?php page_end();
