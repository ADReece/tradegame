<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
if (is_post()) {
    csrf_check();
    $err = train_stat($pid, (string)($_POST['train'] ?? ''));
    flash($err ? 'danger' : 'success', $err ?: 'The Sensei nods. Your training paid off.');
    redirect('training.php');
}
$p = player_get($pid, false);
page_start('Training');
?>
<h1>Training</h1>
<p class="muted">The Sensei trains your base stats for silver. Each stat is capped by your level, so keep hunting.</p>
<div class="grid">
<?php foreach (TRAIN_STATS as $stat => $def): $cur = (int)$p[$stat]; $cap = train_cap($stat, $p['level']); $cost = train_cost($stat, $cur); $capped = $cur + $def['step'] > $cap; $afford = $p['silver'] >= $cost; ?>
  <div class="card" style="margin:0">
    <div class="k muted small"><?= icon($def['icon']) ?> <?= e($def['label']) ?></div>
    <div class="v" style="font-size:1.6rem;font-weight:800"><?= number_format($cur) ?> <small class="muted" style="font-size:.6em">/ cap <?= number_format($cap) ?></small></div>
    <?php if ($capped): ?>
      <p class="muted small">Level up to raise the cap.</p>
    <?php else: ?>
      <p class="small">+<?= $def['step'] ?> for <span class="price"><?= icon('silver') ?> <?= number_format($cost) ?></span></p>
      <form method="post"><?= csrf_field() ?><button class="btn btn-sm" name="train" value="<?= e($stat) ?>" <?= $afford ? '' : 'disabled' ?>>Train</button></form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php page_end();
