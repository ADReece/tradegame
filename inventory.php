<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pid = current_pid();

if (is_post()) {
    csrf_check();
    $err = null;
    if (isset($_POST['use'])) {
        $err = use_item($pid, (int)$_POST['use']);
    } elseif (isset($_POST['unequip'])) {
        $err = unequip_slot($pid, (int)$_POST['unequip']);
    } elseif (isset($_POST['salvage'])) {
        $err = salvage_item($pid, (int)$_POST['salvage'], (int)($_POST['qty'] ?? 1));
    }
    if ($err) {
        flash('danger', $err);
    } else {
        foreach (take_log() as $l) {
            flash('success', strip_tags($l['html']));
        }
    }
    redirect('inventory.php' . (isset($_POST['unequip']) ? '' : '#' . ($_POST['tab'] ?? '')));
}

$me = player_get($pid);
$items = inventory_list($pid);
page_start('Inventory');
$groups = [];
foreach ($items as $it) {
    $g = match ($it['slot']) {
        SLOT_WEAPON, SLOT_SHIELD, SLOT_ARMOUR => 'Gear',
        SLOT_PET => 'Pets',
        SLOT_TRINKET => 'Trinkets',
        SLOT_CRATE, SLOT_KEY => 'Crates and keys',
        default => 'Consumables',
    };
    $groups[$g][] = $it;
}
$order = ['Gear', 'Pets', 'Trinkets', 'Consumables', 'Crates and keys'];
?>
<div class="card-head"><h1>Inventory</h1><a class="btn btn-ghost btn-sm" href="player.php">Equipment</a></div>
<?php if (!$items): ?><div class="card muted">Your bag is empty. Go <a href="hunt.php">hunting</a>.</div><?php endif; ?>
<?php foreach ($order as $g): if (empty($groups[$g])) continue; ?>
<h2 style="margin-top:8px"><?= e($g) ?> <span class="muted small">(<?= count($groups[$g]) ?>)</span></h2>
<div class="grid">
  <?php foreach ($groups[$g] as $it):
    $actions = '';
    if ($it['useaction'] === USE_WEAR) {
        $ok = can_use($it, $me);
        $cmp = item_compare($it, $me);
        $diff = [];
        foreach (['atk' => 'atk', 'def' => 'def', 'hp' => 'hp'] as $k => $ic) {
            if ($cmp[$k]) $diff[] = '<span class="' . ($cmp[$k] > 0 ? 'ok' : 'bad') . '" style="color:var(--' . ($cmp[$k] > 0 ? 'ok' : 'danger') . ')">' . icon($ic) . ($cmp[$k] > 0 ? '+' : '') . $cmp[$k] . '</span>';
        }
        $actions .= action_form('inventory.php', ['use' => $it['id']], 'Equip', 'btn btn-sm' . ($ok ? '' : ' btn-ghost'));
        if ($diff) $actions .= '<span class="small" style="align-self:center">' . implode(' ', $diff) . '</span>';
        $actions .= action_form('inventory.php', ['salvage' => $it['id'], 'qty' => 1], 'Salvage +' . (SALVAGE_DUST[$it['rarity']] ?? 1) . ' dust', 'btn btn-ghost btn-sm', 'Salvage ' . $it['name'] . ' into dust? This cannot be undone.');
    } elseif ($it['useaction'] === USE_CONSUME) {
        $actions .= action_form('inventory.php', ['use' => $it['id']], 'Use', 'btn btn-sm');
    } elseif ($it['slot'] === SLOT_CRATE) {
        $actions .= '<a class="btn btn-sm" href="crates.php">Open at the crates page</a>';
    }
    if ($it['slot'] !== SLOT_KEY) {
        $actions .= '<a class="btn btn-ghost btn-sm" href="newAuction.php?item=' . $it['id'] . '">Sell</a>';
    }
    echo item_card($it, $me, $actions, $it['amount']);
  endforeach; ?>
</div>
<?php endforeach; ?>
<?php page_end();
