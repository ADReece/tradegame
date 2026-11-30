<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();
if (is_post()) {
    csrf_check();
    $raidId = isset($_POST['raid_id']) && $_POST['raid_id'] !== '' ? (int)$_POST['raid_id'] : null;
    raid_attack($pid, $raidId);
    stash_log('raid');
    redirect('raid.php');
}
$log = unstash_log('raid');
$events = raid_events_active();
$world = raid_current();
$next = raid_event_next();
$me = player_get($pid);

/** One boss: health, strike button, your damage and the leaderboard. */
function raid_panel(array $raid, array $me, int $pid, bool $event): string
{
    $boss = enemy_get((int)$raid['boss_eid']);
    $board = raid_leaderboard((int)$raid['id']);
    $mine = db_row('SELECT * FROM raid_damage WHERE raid_id = ? AND pid = ?', [(int)$raid['id'], $pid]);
    $raiders = (int)db_val('SELECT COUNT(*) FROM raid_damage WHERE raid_id = ?', [(int)$raid['id']]);
    $canStrike = $me['energy'] >= ENERGY_RAID && $me['hp'] > 0;
    $sub = '<div class="muted small">' . ($event ? 'Escapes in ' : 'Ends in ') . e(time_until(strtotime($raid['ends_at'] . ' UTC')))
        . ' · ' . $raiders . ' ' . ($raiders === 1 ? 'raider' : 'raiders') . '</div>';
    ob_start(); ?>
<div class="card raid-card<?= $event ? ' raid-event raid-' . e($raid['kind']) : '' ?>">
  <div class="card-head"><h2><?= e(raid_label($raid)) ?></h2><?php if ($event): ?><span class="live-pill">Live</span><?php endif; ?></div>
  <?= enemy_card($boss, $sub) ?>
  <?= stat_bar((int)$raid['hp'], (int)$raid['max_hp'], 'boss', 'Boss health') ?>
  <form method="post" class="row" style="margin-top:14px">
    <?= csrf_field() ?>
    <input type="hidden" name="raid_id" value="<?= $event ? (int)$raid['id'] : '' ?>">
    <button class="btn btn-danger btn-lg" <?= $canStrike ? '' : 'disabled' ?>><?= icon('boss') ?> Strike (<?= ENERGY_RAID ?> energy)</button>
    <span class="muted small">Three blows at 150% damage. The boss hits back once.<?= $event ? ' Kill it before it escapes: everyone who took part shares the rewards.' : ' Top damage wins a Gilded Cache; everyone who takes part gets silver, XP and a crate.' ?></span>
  </form>
  <div class="grid-2" style="margin-top:14px">
    <div><h3>Your contribution</h3><?php if ($mine): ?><div class="v" style="font-size:1.4rem;font-weight:800"><?= number_format((int)$mine['dmg']) ?> <small class="muted" style="font-size:.6em">damage in <?= (int)$mine['hits'] ?> <?= (int)$mine['hits'] === 1 ? 'strike' : 'strikes' ?></small></div><?php else: ?><p class="muted">You have not struck this boss yet.</p><?php endif; ?></div>
    <div><h3>Leaderboard</h3>
      <?php if (!$board): ?><p class="muted">Nobody has struck yet.</p><?php else: ?>
      <table class="data"><?php foreach ($board as $i => $b): ?><tr class="<?= (int)$b['pid'] === $pid ? 'my-row' : '' ?>"><td class="muted"><?= $i + 1 ?></td><td><?= e($b['name']) ?></td><td class="num"><?= number_format((int)$b['dmg']) ?></td></tr><?php endforeach; ?></table>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php
    return ob_get_clean();
}

page_start('Raids');
?>
<h1>Raids</h1>
<?= render_log($log) ?>

<div class="card raid-schedule">
  <div>
    <div class="muted small">Raid events (UK time)</div>
    <div><b>Daily</b> 12:00 and 20:00 · <b>Weekly</b> Saturday 21:00</div>
  </div>
  <?php if ($next): ?>
  <div class="raid-next">
    <div class="muted small">Next: <?= e(RAID_EVENTS[$next['kind']]['label']) ?></div>
    <div><b><?= e(raid_event_time($next['start'])) ?></b> <span class="muted">in <?= e(time_until($next['start'])) ?></span></div>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($events as $ev): ?>
<?= raid_panel($ev, $me, $pid, true) ?>
<?php endforeach; ?>

<?php if (!$events): $last = raid_event_last(); ?>
<?php if ($last && strtotime($last['ended_at'] . ' UTC') > time() - 6 * 3600): $lb = enemy_get((int)$last['boss_eid']); $top = raid_leaderboard((int)$last['id'], 1); ?>
<div class="card muted">
  The last <?= e(strtolower(raid_label($last))) ?> (<?= e($lb['name']) ?>, <?= e(raid_event_time(strtotime($last['scheduled_for'] . ' UTC'))) ?>)
  <?= $last['status'] === 'slain' ? 'was slain' . ($top ? '. Top damage: ' . e($top[0]['name']) . '.' : '.') : 'escaped before it could be killed.' ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($world): ?>
<?= raid_panel($world, $me, $pid, false) ?>
<?php else: $lastWorld = db_row("SELECT * FROM raids WHERE kind = 'world' ORDER BY id DESC LIMIT 1"); ?>
<div class="card muted">The last world boss was <?= $lastWorld && $lastWorld['status'] === 'slain' ? 'slain' : 'driven off' ?>. A new one will appear within the hour.</div>
<?php endif; ?>
<?php page_end();
