<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$me = player_get(current_pid());
$logs = attack_logs($me['pid']);
page_start('Attack log');
?>
<div class="card-head"><h1>Attack log</h1><a class="btn btn-ghost btn-sm" href="rankings.php">Rankings</a></div>
<?php if (!$logs): ?><div class="card muted">A clean slate. Nobody has fought you yet.</div><?php endif; ?>
<div class="card table-wrap">
<table class="data">
  <tr><th>When</th><th>Fight</th><th>Result</th><th class="num">Silver</th><th></th></tr>
  <?php foreach ($logs as $l):
    $att = player_get((int)$l['attacker'], false); $def = player_get((int)$l['defender'], false);
    $iAttacked = (int)$l['attacker'] === $me['pid'];
    $won = (int)$l['winner'] === $me['pid'];
    $draw = (int)$l['winner'] === 0;
    $other = $iAttacked ? $def : $att;
  ?>
  <tr>
    <td class="muted small"><?= e(time_ago(strtotime($l['time']))) ?></td>
    <td><?= $iAttacked ? 'You attacked' : 'Attacked by' ?> <a href="player.php?pid=<?= (int)($other['pid'] ?? 0) ?>"><?= e($other['name'] ?? 'unknown') ?></a></td>
    <td><?php if ($draw): ?><span class="pill">Draw</span><?php elseif ($won): ?><span class="badge r2">Won</span><?php else: ?><span class="badge r6">Lost</span><?php endif; ?></td>
    <td class="num" style="color:var(--<?= $won ? 'ok' : ($draw ? 'muted' : 'danger') ?>)"><?= $draw ? '0' : ($won ? '+' : '-') . number_format((int)$l['silver']) ?></td>
    <td><?php if (!$iAttacked && $other): ?><a class="btn btn-danger btn-sm" href="fight.php?eid=<?= (int)$other['pid'] ?>">Revenge</a><?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php page_end();
