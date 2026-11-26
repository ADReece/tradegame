<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();

if (is_post()) {
    csrf_check();
    $me = player_get($pid);
    if (isset($_POST['search'])) {
        unset($_SESSION['hunt_enemy']);
        if ($me['energy'] < ENERGY_SEARCH + hunt_energy_cost($me, true)) {
            flash('warning', 'You are too tired to hunt. Energy recovers over time, or drink an energy potion.');
        } elseif ($me['hp'] <= 0) {
            flash('warning', 'You are unconscious. Wait for your health to recover or drink a health potion.');
        } else {
            $enemy = select_enemy($me['level']);
            change_energy($pid, -ENERGY_SEARCH);
            if ($enemy) {
                $_SESSION['hunt_enemy'] = $enemy['eid'];
            } else {
                flash('info', 'You found nothing but wind and grass.');
            }
        }
    } elseif (isset($_POST['fight']) && !empty($_SESSION['hunt_enemy'])) {
        $eid = (int)$_SESSION['hunt_enemy'];
        unset($_SESSION['hunt_enemy']);
        hunt($pid, $eid);
        stash_log('hunt');
    } elseif (isset($_POST['flee'])) {
        unset($_SESSION['hunt_enemy']);
        flash('info', 'You slip away unseen.');
    }
    redirect('hunt.php');
}

$me = player_get($pid);
$enemy = !empty($_SESSION['hunt_enemy']) ? enemy_get((int)$_SESSION['hunt_enemy']) : null;
$log = unstash_log('hunt');
page_start('Hunting');
?>
<div class="card-head"><h1>Hunting</h1><span class="pill"><?= icon('energy') ?> <?= $me['energy'] ?>/<?= $me['maxenergy'] ?></span></div>
<?= render_log($log) ?>
<?php if ($enemy): ?>
<div class="card">
  <?= enemy_card($enemy) ?>
  <form method="post" class="row">
    <?= csrf_field() ?>
    <button class="btn btn-lg" name="fight" value="1"><?= icon('sword') ?> Fight (<?= hunt_energy_cost($me, true) ?> energy)</button>
    <button class="btn btn-ghost" name="flee" value="1">Flee</button>
    <span class="muted small">Losing costs <?= hunt_energy_cost($me, false) ?> energy and leaves you wounded.</span>
  </form>
</div>
<?php else: ?>
<div class="card">
  <p>Search the wilds for a creature near your level. Rarer creatures are tougher and carry better loot, sometimes a crate.</p>
  <form method="post" class="row">
    <?= csrf_field() ?>
    <button class="btn btn-lg" name="search" value="1"><?= icon('sword') ?> Search (<?= ENERGY_SEARCH ?> energy)</button>
    <?php [$lo, $hi] = hunt_level_window($me['level']); ?>
    <span class="muted small">Creatures level <?= $lo ?>–<?= $hi ?></span>
  </form>
</div>
<?php endif; ?>
<?php page_end();
