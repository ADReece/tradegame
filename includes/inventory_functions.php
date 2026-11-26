<?php
/**
 * Equipping, consuming and comparing items.
 */

/** The stat that gates an item: weapons need attack, shields/armour need defence, the rest need level. */
function item_requirement(array $item): array
{
    return match ($item['slot']) {
        SLOT_WEAPON => ['atk', 'attack'],
        SLOT_SHIELD, SLOT_ARMOUR => ['def', 'defence'],
        default => ['level', 'level'],
    };
}

function can_use(array $item, array $player): bool
{
    [$stat] = item_requirement($item);
    $value = $stat === 'level' ? $player['level'] : $player['base_' . $stat];
    return $value >= $item['levelreq'];
}

function equipped_in_slot(int $pid, int $slot): ?int
{
    $col = SLOT_COLUMNS[$slot] ?? null;
    if (!$col) return null;
    $v = db_val("SELECT `$col` FROM `players-equipped` WHERE id = ?", [$pid]);
    return $v ? (int)$v : null;
}

/** Unequips whatever is in a slot, returning it to the inventory. */
function unequip_slot(int $pid, int $slot): ?string
{
    $col = SLOT_COLUMNS[$slot] ?? null;
    if (!$col) return 'Bad slot.';
    $current = equipped_in_slot($pid, $slot);
    if (!$current) return 'Nothing is equipped there.';
    db_transaction(function () use ($pid, $col, $current) {
        db_exec("UPDATE `players-equipped` SET `$col` = NULL WHERE id = ?", [$pid]);
        give_item($pid, $current, 1, false);
    });
    player_forget();
    clamp_hp($pid);
    return null;
}

/** Keeps HP within the (possibly reduced) max after a gear change. */
function clamp_hp(int $pid): void
{
    $p = player_get($pid);
    db_exec('UPDATE players SET hp = LEAST(hp, ?) WHERE pid = ?', [$p['maxhp'], $pid]);
    player_forget();
}

/**
 * Uses an inventory item: equips wearables, drinks consumables.
 * Crates are opened on the crates page. Returns an error string or null.
 */
function use_item(int $pid, int $iid): ?string
{
    $item = item_get($iid);
    $p = player_get($pid);
    if (!$item || !$p) return 'No such item.';
    if (!has_item($pid, $iid)) return 'You do not have that item.';

    if ($item['useaction'] === USE_WEAR) {
        if (!can_use($item, $p)) {
            [, $label] = item_requirement($item);
            return 'You need ' . $item['levelreq'] . ' ' . $label . ' to use ' . $item['name'] . '.';
        }
        $col = SLOT_COLUMNS[$item['slot']] ?? null;
        if (!$col) return 'That cannot be equipped.';
        db_transaction(function () use ($pid, $iid, $col) {
            $current = db_val("SELECT `$col` FROM `players-equipped` WHERE id = ?", [$pid]);
            remove_item($pid, $iid, 1);
            if ($current) {
                give_item($pid, (int)$current, 1, false);
            }
            db_exec("UPDATE `players-equipped` SET `$col` = ? WHERE id = ?", [$iid, $pid]);
        });
        player_forget();
        clamp_hp($pid);
        log_line(item_tag($item) . ' equipped.', 'info');
        return null;
    }

    if ($item['useaction'] === USE_CONSUME) {
        $fx = $item['effects'];
        if (!$fx) {
            // Legacy potions without an effects column.
            $fx = str_contains(strtolower($item['name']), 'energy') ? ['energy' => 50] : ['hp' => 50];
        }
        $msgs = [];
        if (!empty($fx['hp_pct'])) {
            $heal = (int)ceil($p['maxhp'] * $fx['hp_pct'] / 100);
            change_hp($pid, $heal);
            $msgs[] = 'restored ' . $heal . ' HP';
        }
        if (!empty($fx['hp'])) {
            change_hp($pid, (int)$fx['hp']);
            $msgs[] = 'restored ' . (int)$fx['hp'] . ' HP';
        }
        if (!empty($fx['energy'])) {
            change_energy($pid, (int)$fx['energy']);
            $msgs[] = 'restored ' . (int)$fx['energy'] . ' energy';
        }
        if (!empty($fx['gold'])) {
            change_gold($pid, (int)$fx['gold'], false);
            $msgs[] = 'gained ' . (int)$fx['gold'] . ' gold';
        }
        remove_item($pid, $iid, 1);
        log_line('You use ' . item_tag($item) . ' and ' . (implode(', ', $msgs) ?: 'feel nothing') . '.', 'info');
        return null;
    }

    if ($item['useaction'] === USE_OPEN) {
        return 'Take that to the Crates page to open it.';
    }
    return 'That item cannot be used.';
}

/** Consumable effects are stored in the same JSON column but use their own keys. */
function item_hydrate_consumable(array $item): array
{
    if ($item['useaction'] !== USE_CONSUME || empty($item['effects_raw'])) return $item;
    return $item;
}

/** Equipped-vs-candidate stat difference for the tooltip. */
function item_compare(array $item, array $player): ?array
{
    if ($item['useaction'] !== USE_WEAR) return null;
    $current = $player['gear'][$item['slot']] ?? null;
    return [
        'atk' => $item['atkup'] - ($current['atkup'] ?? 0),
        'def' => $item['defup'] - ($current['defup'] ?? 0),
        'hp' => $item['hpup'] - ($current['hpup'] ?? 0),
    ];
}
