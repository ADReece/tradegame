<?php
/**
 * Core game logic: players, items, enemies, hunting, PvP, auctions, training, raids.
 * All database access uses prepared statements (see db.php).
 */

// ===========================================================================
// Players
// ===========================================================================

/**
 * Loads a player with gear bonuses applied.
 * Adds: base_atk/base_def/base_maxhp, gear (slot => item), effects (map), is_shielded.
 */
function player_get(int $pid, bool $withGear = true): ?array
{
    static $cache = [];
    static $gen = 0;
    if ($gen !== ($GLOBALS['player_gen'] ?? 0)) {
        $cache = [];
        $gen = $GLOBALS['player_gen'] ?? 0;
    }
    $ck = $pid . ($withGear ? 'g' : 'b');
    if (isset($cache[$ck])) {
        return $cache[$ck];
    }
    $p = db_row('SELECT * FROM players WHERE pid = ?', [$pid]);
    if (!$p) {
        return null;
    }
    foreach (['level', 'exp', 'reqxp', 'rating', 'maxhp', 'hp', 'maxenergy', 'energy', 'atk', 'def', 'silver', 'gold', 'dust', 'crate_pity', 'is_bot'] as $k) {
        $p[$k] = (int)($p[$k] ?? 0);
    }
    $p['base_atk'] = $p['atk'];
    $p['base_def'] = $p['def'];
    $p['base_maxhp'] = $p['maxhp'];
    $p['gear'] = [];
    $p['effects'] = [];
    $p['is_shielded'] = $p['shield_expires'] !== null && (int)$p['shield_expires'] > time();

    if ($withGear) {
        $eq = db_row('SELECT * FROM `players-equipped` WHERE id = ?', [$pid]);
        if ($eq) {
            foreach (SLOT_COLUMNS as $slot => $col) {
                if (!empty($eq[$col])) {
                    $item = item_get((int)$eq[$col]);
                    if ($item) {
                        $p['gear'][$slot] = $item;
                        $p['atk'] += (int)$item['atkup'];
                        $p['def'] += (int)$item['defup'];
                        $p['maxhp'] += (int)$item['hpup'];
                        foreach ($item['effects'] as $k => $v) {
                            $p['effects'][$k] = ($p['effects'][$k] ?? 0) + $v;
                        }
                    }
                }
            }
        }
    }
    $cache[$ck] = $p;
    return $p;
}

/** Drops the per-request player cache after a write. */
function player_forget(): void
{
    $GLOBALS['player_gen'] = ($GLOBALS['player_gen'] ?? 0) + 1;
}

function player_by_name(string $name): ?array
{
    return db_row('SELECT * FROM players WHERE name = ?', [$name]);
}

/** Registers a player. Returns an error string or null on success. */
function register_player(string $name, string $email, string $pass): ?string
{
    $name = trim($name);
    $email = trim($email);
    if (!preg_match('/^[A-Za-z0-9_]{3,16}$/', $name)) {
        return 'Names are 3 to 16 letters, numbers or underscores.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        return 'That email address does not look right.';
    }
    if (strlen($pass) < 8) {
        return 'Passwords need at least 8 characters.';
    }
    if (db_val('SELECT COUNT(*) FROM players WHERE name = ?', [$name])) {
        return 'That name is taken.';
    }
    if (db_val('SELECT COUNT(*) FROM players WHERE email = ?', [$email])) {
        return 'That email is already registered.';
    }
    db_transaction(function () use ($name, $email, $pass) {
        db_exec(
            'INSERT INTO players (joindate, email, name, pass, reqxp, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [(string)time(), $email, $name, password_hash($pass, PASSWORD_DEFAULT), xp_for_level(1)]
        );
        $pid = db_insert_id();
        db_exec('INSERT INTO `players-equipped` (id) VALUES (?)', [$pid]);
        // Starter kit.
        foreach (['bronze_sword', 'bronze_shield', 'bronze_armour'] as $k) {
            give_item($pid, item_id_by_key($k), 1, false);
        }
        give_item($pid, item_id_by_key('potion_hp'), 3, false);
    });
    return null;
}

/** Verifies credentials. Returns the player row or null. Upgrades legacy MD5 hashes. */
function login_player(string $name, string $pass): ?array
{
    $p = player_by_name(trim($name));
    if (!$p) {
        return null;
    }
    $ok = false;
    if (strlen($p['pass']) === 32 && ctype_xdigit($p['pass'])) {
        // Legacy unsalted MD5 account: verify and upgrade.
        if (hash_equals($p['pass'], md5($pass))) {
            $ok = true;
            db_exec('UPDATE players SET pass = ? WHERE pid = ?', [password_hash($pass, PASSWORD_DEFAULT), (int)$p['pid']]);
        }
    } elseif (password_verify($pass, $p['pass'])) {
        $ok = true;
        if (password_needs_rehash($p['pass'], PASSWORD_DEFAULT)) {
            db_exec('UPDATE players SET pass = ? WHERE pid = ?', [password_hash($pass, PASSWORD_DEFAULT), (int)$p['pid']]);
        }
    }
    return $ok ? $p : null;
}

function touch_player(int $pid): void
{
    db_exec('UPDATE players SET last_seen = ? WHERE pid = ?', [time(), $pid]);
}

// ---------------------------------------------------------------------------
// Stat changes. These write with arithmetic in SQL so concurrent requests
// cannot lose updates.
// ---------------------------------------------------------------------------
function change_silver(int $pid, int $delta, bool $log = true): void
{
    if ($delta === 0) return;
    db_exec('UPDATE players SET silver = GREATEST(0, silver + ?) WHERE pid = ?', [$delta, $pid]);
    player_forget();
    if ($log) {
        log_line(icon('silver') . ' ' . number_format(abs($delta)) . ' silver ' . ($delta > 0 ? 'gained' : 'lost') . '.', $delta > 0 ? 'reward' : 'penalty');
    }
}

function change_gold(int $pid, int $delta, bool $log = true): void
{
    if ($delta === 0) return;
    db_exec('UPDATE players SET gold = GREATEST(0, gold + ?) WHERE pid = ?', [$delta, $pid]);
    player_forget();
    if ($log) {
        log_line(icon('gold') . ' ' . number_format(abs($delta)) . ' gold ' . ($delta > 0 ? 'gained' : 'spent') . '.', $delta > 0 ? 'reward' : 'penalty');
    }
}

function change_dust(int $pid, int $delta): void
{
    if ($delta === 0) return;
    db_exec('UPDATE players SET dust = GREATEST(0, dust + ?) WHERE pid = ?', [$delta, $pid]);
    player_forget();
}

function change_hp(int $pid, int $delta): void
{
    $p = player_get($pid);
    if (!$p) return;
    db_exec('UPDATE players SET hp = GREATEST(0, LEAST(?, hp + ?)) WHERE pid = ?', [$p['maxhp'], $delta, $pid]);
    player_forget();
}

function set_hp(int $pid, int $hp): void
{
    db_exec('UPDATE players SET hp = GREATEST(0, ?) WHERE pid = ?', [$hp, $pid]);
    player_forget();
}

function change_energy(int $pid, int $delta): void
{
    db_exec('UPDATE players SET energy = GREATEST(0, LEAST(maxenergy, energy + ?)) WHERE pid = ?', [$delta, $pid]);
    player_forget();
}

function change_rating(int $pid, int $delta): void
{
    db_exec('UPDATE players SET rating = rating + ? WHERE pid = ?', [$delta, $pid]);
    player_forget();
}

/** Adds experience and handles any number of level-ups. */
function give_exp(int $pid, int $xp): void
{
    $p = player_get($pid);
    if (!$p || $xp <= 0) return;
    log_line('<b>' . number_format($xp) . '</b> experience gained.', 'reward');
    $exp = $p['exp'] + $xp;
    $level = $p['level'];
    $req = max(1, $p['reqxp']);
    $levelled = false;
    while ($exp >= $req && $level < LEVEL_CAP) {
        $exp -= $req;
        $level++;
        $req = xp_for_level($level);
        $levelled = true;
    }
    db_exec('UPDATE players SET exp = ?, level = ?, reqxp = ? WHERE pid = ?', [$exp, $level, $req, $pid]);
    player_forget();
    if ($levelled) {
        $p2 = player_get($pid);
        db_exec('UPDATE players SET hp = ?, energy = maxenergy WHERE pid = ?', [$p2['maxhp'], $pid]);
        player_forget();
        log_line('<b>Level up!</b> You are now level ' . $level . '. HP and energy fully restored.', 'levelup');
    }
}

/**
 * Applies the regeneration a player has earned since their last tick:
 * 10% of max HP and 3 energy per minute, plus pet/trinket bonuses.
 * Called on every page load for the current player and from cron for everyone,
 * so the game works with or without cron.
 */
function regen_tick(int $pid): void
{
    $row = db_row('SELECT last_regen FROM players WHERE pid = ?', [$pid]);
    if (!$row) return;
    $now = time();
    $last = (int)($row['last_regen'] ?? 0);
    if ($last === 0) {
        db_exec('UPDATE players SET last_regen = ? WHERE pid = ?', [$now, $pid]);
        return;
    }
    $ticks = min(1440, intdiv($now - $last, 60));
    if ($ticks < 1) return;
    // Claim the ticks atomically so two concurrent requests cannot both apply them.
    $n = db_exec('UPDATE players SET last_regen = last_regen + ? WHERE pid = ? AND last_regen = ?', [$ticks * 60, $pid, $last]);
    if ($n === 0) return;
    $p = player_get($pid);
    $hpPct = 10 + (int)($p['effects']['hp_regen_pct'] ?? 0);
    $energy = 3 + (int)($p['effects']['energy_regen'] ?? 0);
    $heal = (int)ceil($p['maxhp'] * $hpPct / 100) * $ticks;
    db_exec('UPDATE players SET hp = LEAST(?, hp + ?), energy = LEAST(maxenergy, energy + ?) WHERE pid = ?', [$p['maxhp'], $heal, $energy * $ticks, $pid]);
    player_forget();
}

function give_shield(int $pid, int $seconds): void
{
    db_exec('UPDATE players SET shield_expires = ? WHERE pid = ?', [time() + $seconds, $pid]);
    player_forget();
}

function is_shielded(array $p): bool
{
    return $p['shield_expires'] !== null && (int)$p['shield_expires'] > time();
}

/** Claims the daily reward if available. Returns true when granted. */
function claim_daily(int $pid): bool
{
    $today = gmdate('Y-m-d');
    $n = db_exec('UPDATE players SET last_daily = ? WHERE pid = ? AND (last_daily IS NULL OR last_daily < ?)', [$today, $pid, $today]);
    if ($n === 0) {
        return false;
    }
    $p = player_get($pid);
    change_gold($pid, DAILY_GOLD, false);
    change_silver($pid, 40 * $p['level'] + 60, false);
    return true;
}

function daily_available(array $p): bool
{
    return empty($p['last_daily']) || $p['last_daily'] < gmdate('Y-m-d');
}

// ===========================================================================
// Items
// ===========================================================================

/** Loads an item with its effects decoded. Cached per request. */
function item_get(int $iid): ?array
{
    static $cache = [];
    if (!array_key_exists($iid, $cache)) {
        $row = db_row('SELECT * FROM items WHERE id = ?', [$iid]);
        $cache[$iid] = $row ? item_hydrate($row) : null;
    }
    return $cache[$iid];
}

function item_hydrate(array $row): array
{
    foreach (['id', 'rarity', 'slot', 'levelreq', 'atkup', 'defup', 'hpup', 'useaction'] as $k) {
        $row[$k] = (int)$row[$k];
    }
    $row['crate_tier'] = isset($row['crate_tier']) ? (int)$row['crate_tier'] : null;
    $effects = [];
    if (!empty($row['effects'])) {
        $decoded = json_decode($row['effects'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $k => $v) {
                if (isset(EFFECT_KEYS[$k]) || in_array($k, CONSUME_EFFECT_KEYS, true)) {
                    $effects[$k] = (int)$v;
                }
            }
        }
    }
    $row['effects'] = $effects;
    return $row;
}

function item_id_by_key(string $key): int
{
    static $cache = [];
    if (!isset($cache[$key])) {
        $cache[$key] = (int)db_val('SELECT id FROM items WHERE `key` = ?', [$key]);
    }
    return $cache[$key];
}

function item_by_key(string $key): ?array
{
    $id = item_id_by_key($key);
    return $id ? item_get($id) : null;
}

function has_item(int $pid, int $iid, int $qty = 1): bool
{
    return (int)db_val('SELECT COALESCE(SUM(amount),0) FROM `players-inventory` WHERE pid = ? AND item = ?', [$pid, $iid]) >= $qty;
}

function inventory_count(int $pid, int $iid): int
{
    return (int)db_val('SELECT COALESCE(SUM(amount),0) FROM `players-inventory` WHERE pid = ? AND item = ?', [$pid, $iid]);
}

/** Inventory rows joined with item data, ordered by slot then rarity. */
function inventory_list(int $pid): array
{
    $rows = db_all('SELECT inv.amount, i.* FROM `players-inventory` inv JOIN items i ON i.id = inv.item WHERE inv.pid = ? AND inv.amount > 0 ORDER BY i.slot, i.rarity DESC, i.levelreq DESC, i.name', [$pid]);
    return array_map(function ($r) {
        $r = item_hydrate($r);
        $r['amount'] = (int)$r['amount'];
        return $r;
    }, $rows);
}

function give_item(int $pid, int $iid, int $amount = 1, bool $log = true): void
{
    if ($iid <= 0 || $amount <= 0) return;
    $n = db_exec('UPDATE `players-inventory` SET amount = amount + ? WHERE pid = ? AND item = ?', [$amount, $pid, $iid]);
    if ($n === 0) {
        db_exec('INSERT INTO `players-inventory` (pid, item, amount) VALUES (?, ?, ?)', [$pid, $iid, $amount]);
    }
    if ($log) {
        log_line(item_tag($iid) . ($amount > 1 ? ' ×' . $amount : '') . ' added to your inventory.', 'loot');
    }
}

/** Removes items. Returns false if the player does not have enough. */
function remove_item(int $pid, int $iid, int $amount = 1): bool
{
    $n = db_exec('UPDATE `players-inventory` SET amount = amount - ? WHERE pid = ? AND item = ? AND amount >= ?', [$amount, $pid, $iid, $amount]);
    if ($n === 0) {
        return false;
    }
    db_exec('DELETE FROM `players-inventory` WHERE pid = ? AND item = ? AND amount <= 0', [$pid, $iid]);
    return true;
}

// ===========================================================================
// Enemies
// ===========================================================================
function enemy_get(int $eid): ?array
{
    $e = db_row('SELECT * FROM enemies WHERE eid = ?', [$eid]);
    if (!$e) return null;
    foreach (['eid', 'level', 'hp', 'atk', 'def', 'expdrop', 'rarity'] as $k) {
        $e[$k] = (int)$e[$k];
    }
    $e['effects'] = [];
    return $e;
}

/** Picks an enemy for a hunt at the given player level. */
function select_enemy(int $level): ?array
{
    [$lo, $hi] = hunt_level_window($level);
    $rarity = roll_hunt_rarity();
    // Prefer the rolled rarity, fall back to anything at or below it.
    $e = db_row('SELECT * FROM enemies WHERE level BETWEEN ? AND ? AND rarity = ? AND is_boss = 0 ORDER BY RAND() LIMIT 1', [$lo, $hi, $rarity]);
    if (!$e) {
        $e = db_row('SELECT * FROM enemies WHERE level BETWEEN ? AND ? AND rarity <= ? AND is_boss = 0 ORDER BY RAND() LIMIT 1', [$lo, $hi, $rarity]);
    }
    if (!$e) {
        $e = db_row('SELECT * FROM enemies WHERE is_boss = 0 ORDER BY ABS(level - ?) ASC, RAND() LIMIT 1', [$level]);
    }
    return $e ? enemy_get((int)$e['eid']) : null;
}

// ===========================================================================
// Loot
// ===========================================================================

/** Picks a random droppable item of a rarity near a level. */
function pick_drop_item(int $rarity, int $level): ?array
{
    $bands = [[3, 2], [6, 4], [12, 8]];
    for ($r = $rarity; $r >= 1; $r--) {
        foreach ($bands as [$down, $up]) {
            $row = db_row(
                "SELECT * FROM items WHERE source IN ('drop','both') AND rarity = ? AND slot IN (1,2,3,4,6) AND levelreq BETWEEN ? AND ? ORDER BY RAND() LIMIT 1",
                [$r, max(1, $level - $down), $level + $up]
            );
            if ($row) return item_hydrate($row);
        }
    }
    return null;
}

/** Rolls and grants loot after a hunt victory. */
function loot_drop(array $enemy, int $pid, array $effects): void
{
    $rarity = (int)$enemy['rarity'];
    $level = (int)$enemy['level'];

    if (mt_rand() / mt_getrandmax() <= loot_chance($rarity, $effects)) {
        $count = loot_count($rarity);
        for ($i = 0; $i < $count; $i++) {
            $item = pick_drop_item(roll_drop_rarity($rarity), $level);
            if ($item) {
                log_line('The ' . e($enemy['name']) . ' drops ' . item_tag($item) . '!', 'loot');
                give_item($pid, $item['id'], 1, false);
            }
        }
    }
    // Consumables are separate so they do not crowd out gear.
    if (mt_rand(1, 100) <= 12) {
        $key = mt_rand(1, 100) <= 60 ? 'potion_hp' : 'potion_energy';
        if ($level >= 30 && mt_rand(1, 100) <= 50) {
            $key = $key === 'potion_hp' ? 'potion_hp_greater' : 'potion_energy_greater';
        }
        $id = item_id_by_key($key);
        if ($id) {
            log_line('You find ' . item_tag($id) . ' among the remains.', 'loot');
            give_item($pid, $id, 1, false);
        }
    }
    if (mt_rand() / mt_getrandmax() <= crate_chance($rarity, $effects)) {
        $tier = crate_tier_for_level($level);
        $id = item_id_by_key(CRATE_TIERS[$tier]['key']);
        if ($id) {
            log_line('<b>A crate!</b> The ' . e($enemy['name']) . ' was guarding ' . item_tag($id) . '.', 'crate');
            give_item($pid, $id, 1, false);
        }
    }
}

// ===========================================================================
// Hunting
// ===========================================================================

/** Energy a hunt victory costs this player, after trinket discounts. */
function hunt_energy_cost(array $p, bool $won): int
{
    $base = $won ? ENERGY_HUNT_WIN : ENERGY_HUNT_LOSS;
    return max(1, $base - (int)($p['effects']['hunt_energy'] ?? 0));
}

/**
 * Fights the enemy. Writes the fight to the game log and returns
 * 'win', 'loss', 'draw' or null when the player could not fight.
 */
function hunt(int $pid, int $eid): ?string
{
    $p = player_get($pid);
    $e = enemy_get($eid);
    if (!$p || !$e) return null;
    if ($p['energy'] < hunt_energy_cost($p, true)) {
        log_line('You are too tired to fight. Rest a while.', 'warning');
        return null;
    }
    if ($p['hp'] <= 0) {
        log_line('You are unconscious. Wait for your health to recover or drink a potion.', 'warning');
        return null;
    }

    $pHp = $p['hp'];
    $eHp = $e['hp'];
    $taken = 0;
    $round = 0;
    $lifesteal = (int)($p['effects']['lifesteal_pct'] ?? 0);

    log_line('You engage the ' . enemy_tag($e) . ' (level ' . $e['level'] . ', ' . number_format($e['hp']) . ' HP).', 'start');
    while ($pHp > 0 && $eHp > 0 && $round < MAX_ROUNDS) {
        $round++;
        [$pd, $pf] = roll_damage($p, $e);
        $eHp -= $pd;
        $line = '<span class="r">R' . $round . '</span> You hit for <b class="dmg">' . $pd . '</b>' . (in_array('crit', $pf) ? ' <em class="crit">critical!</em>' : '');
        if ($lifesteal > 0 && $pd > 0) {
            $heal = (int)ceil($pd * $lifesteal / 100);
            $pHp = min($p['maxhp'], $pHp + $heal);
            $line .= ' <span class="heal">+' . $heal . ' HP</span>';
        }
        if ($eHp <= 0) {
            log_line($line . '. The ' . e($e['name']) . ' falls.', 'player-hit');
            break;
        }
        [$ed, $ef] = roll_damage($e, $p);
        $pHp -= $ed;
        $taken += $ed;
        $line .= '. ' . e($e['name']) . (in_array('dodge', $ef) ? ' swings and <em class="dodge">you dodge</em>' : ' hits you for <b class="dmg-in">' . $ed . '</b>');
        log_line($line . '. <span class="hp-state">' . max(0, $pHp) . '/' . $p['maxhp'] . ' HP · enemy ' . max(0, $eHp) . '/' . $e['hp'] . '</span>', 'enemy-hit');
    }

    $newHp = max(0, $pHp);
    set_hp($pid, $newHp);

    if ($eHp <= 0) {
        log_line('<b>Victory!</b> You defeated the ' . enemy_tag($e) . ' in ' . $round . ' round' . ($round === 1 ? '' : 's') . '.', 'win');
        $silver = enemy_silver($e);
        if (mt_rand(1, 100) === 100) {
            $silver *= 20;
            log_line('<b>Jackpot!</b> The ' . e($e['name']) . ' was carrying a fortune.', 'crate');
        }
        $silver = (int)round($silver * (1 + ($p['effects']['silver_pct'] ?? 0) / 100));
        change_silver($pid, $silver);
        give_exp($pid, (int)round(enemy_xp($e) * (1 + ($p['effects']['xp_pct'] ?? 0) / 100)));
        loot_drop($e, $pid, $p['effects']);
        change_energy($pid, -hunt_energy_cost($p, true));
        return 'win';
    }
    if ($pHp <= 0) {
        log_line('<b>Defeat.</b> The ' . enemy_tag($e) . ' leaves you for dead. You limp away with nothing.', 'loss');
        change_energy($pid, -hunt_energy_cost($p, false));
        return 'loss';
    }
    log_line('The ' . enemy_tag($e) . ' breaks off and escapes into the wilds.', 'draw');
    change_energy($pid, -ENERGY_SEARCH);
    return 'draw';
}

// ===========================================================================
// PvP (Blood Ranks)
// ===========================================================================
function pvp_can_attack(array $a, array $d): ?string
{
    if ($a['pid'] === $d['pid']) return 'You cannot attack yourself.';
    if (is_shielded($d)) return e($d['name']) . ' is shielded and cannot be attacked right now.';
    if (abs($a['level'] - $d['level']) > PVP_LEVEL_RANGE) {
        return $a['level'] > $d['level'] ? 'That player is too far below your level.' : 'That player is too far above your level.';
    }
    if ($a['energy'] < ENERGY_PVP) return 'You need ' . ENERGY_PVP . ' energy to attack another player.';
    if ($a['hp'] < ceil($a['maxhp'] * 0.2)) return 'You need at least 20% health to attack.';
    return null;
}

/** Resolves an attack. Returns 'win', 'loss', 'draw' or null. */
function pvp_attack(int $attackerId, int $defenderId): ?string
{
    $a = player_get($attackerId);
    $d = player_get($defenderId);
    if (!$a || !$d) return null;
    if ($err = pvp_can_attack($a, $d)) {
        log_line($err, 'warning');
        return null;
    }

    // Defenders fight from prepared ground.
    $dFight = $d;
    $dFight['def'] = (int)round($d['def'] * (1.2 + ($d['effects']['pvp_def_pct'] ?? 0) / 100));

    $aHp = $a['hp'];
    $dHp = max(1, $d['hp']);
    $aTaken = 0;
    $dTaken = 0;
    $round = 0;
    log_line('You charge at ' . e($d['name']) . ' (level ' . $d['level'] . ').', 'start');
    while ($aHp > 0 && $dHp > 0 && $round < 15) {
        $round++;
        [$ad, $af] = roll_damage($a, $dFight);
        $dHp -= $ad;
        $dTaken += $ad;
        $line = '<span class="r">R' . $round . '</span> You hit for <b class="dmg">' . $ad . '</b>' . (in_array('crit', $af) ? ' <em class="crit">critical!</em>' : '');
        if ($dHp <= 0) {
            log_line($line . '. ' . e($d['name']) . ' goes down.', 'player-hit');
            break;
        }
        [$dd, $df] = roll_damage($dFight, $a);
        $aHp -= $dd;
        $aTaken += $dd;
        $line .= '. ' . e($d['name']) . (in_array('dodge', $df) ? ' swings and <em class="dodge">you dodge</em>' : ' hits you for <b class="dmg-in">' . $dd . '</b>');
        log_line($line . '.', 'enemy-hit');
    }

    change_energy($attackerId, -ENERGY_PVP);
    set_hp($attackerId, max(0, $aHp));
    set_hp($defenderId, max(0, $dHp));

    if ($dHp <= 0) {
        $pillage = (int)round($d['silver'] * (PVP_PILLAGE_PCT + ($a['effects']['pillage_pct'] ?? 0) / 100));
        $delta = rating_delta($a['rating'], $d['rating']);
        log_line('<b>Victory!</b> You overpowered ' . e($d['name']) . '.', 'win');
        change_silver($attackerId, $pillage);
        change_silver($defenderId, -$pillage, false);
        change_rating($attackerId, $delta);
        change_rating($defenderId, -$delta);
        give_shield($defenderId, PVP_SHIELD_SECONDS);
        log_line('<b>+' . $delta . '</b> rating. ' . e($d['name']) . ' is shielded for an hour.', 'reward');
        log_attack($attackerId, $defenderId, $attackerId, $aTaken, $dTaken, $pillage);
        return 'win';
    }
    if ($aHp <= 0) {
        $pillage = (int)round($a['silver'] * PVP_PILLAGE_PCT);
        $delta = rating_delta($d['rating'], $a['rating']);
        log_line('<b>Defeat.</b> ' . e($d['name']) . ' beat you back and emptied your pockets.', 'loss');
        change_silver($attackerId, -$pillage);
        change_silver($defenderId, $pillage, false);
        change_rating($attackerId, -$delta);
        change_rating($defenderId, $delta);
        log_line('<b>-' . $delta . '</b> rating.', 'penalty');
        log_attack($attackerId, $defenderId, $defenderId, $aTaken, $dTaken, $pillage);
        return 'loss';
    }
    log_line('Neither of you could land the final blow. A draw.', 'draw');
    log_attack($attackerId, $defenderId, 0, $aTaken, $dTaken, 0);
    return 'draw';
}

function log_attack(int $attacker, int $defender, int $winner, int $attackerTook, int $defenderTook, int $silver): void
{
    db_exec('INSERT INTO attacklog (attacker, defender, winner, damagetaken, damagedone, silver) VALUES (?, ?, ?, ?, ?, ?)', [$attacker, $defender, $winner, $attackerTook, $defenderTook, $silver]);
}

function attack_logs(int $pid, int $limit = 50): array
{
    return db_all('SELECT * FROM attacklog WHERE attacker = ? OR defender = ? ORDER BY time DESC LIMIT ?', [$pid, $pid, $limit]);
}

// ===========================================================================
// Training
// ===========================================================================
function train_stat(int $pid, string $stat): ?string
{
    if (!isset(TRAIN_STATS[$stat])) return 'Unknown stat.';
    $p = player_get($pid, false);
    $current = (int)$p[$stat];
    $step = TRAIN_STATS[$stat]['step'];
    if ($current + $step > train_cap($stat, $p['level'])) {
        return 'You need more levels before the Sensei will train that further.';
    }
    $cost = train_cost($stat, $current);
    if ($p['silver'] < $cost) {
        return 'You cannot afford that (' . number_format($cost) . ' silver).';
    }
    $n = db_exec("UPDATE players SET `$stat` = `$stat` + ?, silver = silver - ? WHERE pid = ? AND silver >= ?", [$step, $cost, $pid, $cost]);
    player_forget();
    return $n ? null : 'Training failed, try again.';
}

// ===========================================================================
// Auctions
// ===========================================================================
function auction_get(int $aid): ?array
{
    return db_row('SELECT * FROM auctions WHERE aid = ?', [$aid]);
}

function auction_end_time(array $a): int
{
    return strtotime($a['date']) + (int)$a['dur'] * 3600;
}

function auction_post(int $pid, int $iid, int $amount, int $dur, int $bid, int $buyout): ?string
{
    $item = item_get($iid);
    if (!$item || in_array($item['slot'], [SLOT_KEY], true)) return 'That item cannot be listed.';
    if ($amount < 1 || $bid < 1 || $buyout < 1 || $bid >= $buyout) return 'The starting bid must be below the buyout, and both above zero.';
    if (!in_array($dur, [6, 12, 24, 48], true)) return 'Choose a valid duration.';
    if (!has_item($pid, $iid, $amount)) return 'You do not have that many to sell.';
    $fee = (int)ceil($buyout * AUCTION_FEE_PCT);
    $p = player_get($pid);
    if ($p['silver'] < $fee) return 'You cannot afford the ' . number_format($fee) . ' silver listing fee.';
    db_transaction(function () use ($pid, $iid, $amount, $dur, $bid, $buyout, $fee) {
        remove_item($pid, $iid, $amount);
        change_silver($pid, -$fee, false);
        db_exec('INSERT INTO auctions (pid, iid, amount, dur, bid, buyout, highbidder) VALUES (?, ?, ?, ?, ?, ?, 0)', [$pid, $iid, $amount, $dur, $bid, $buyout]);
    });
    return null;
}

function auction_bid(int $pid, int $aid, int $bid): ?string
{
    $a = auction_get($aid);
    if (!$a || (int)$a['status'] > 1 || auction_end_time($a) < time()) return 'That auction has ended.';
    if ((int)$a['pid'] === $pid) return 'You cannot bid on your own listing.';
    $min = (int)$a['highbidder'] ? (int)$a['bid'] + 1 : (int)$a['bid'];
    if ($bid < $min) return 'Bid at least ' . number_format($min) . ' silver.';
    if ($bid >= (int)$a['buyout']) return 'That is the buyout price, use Buyout instead.';
    $p = player_get($pid);
    if ($p['silver'] < $bid) return 'You do not have enough silver.';
    db_transaction(function () use ($a, $pid, $aid, $bid) {
        if ((int)$a['highbidder']) {
            change_silver((int)$a['highbidder'], (int)$a['bid'], false);
        }
        change_silver($pid, -$bid, false);
        db_exec('UPDATE auctions SET bid = ?, highbidder = ?, status = 1 WHERE aid = ?', [$bid, $pid, $aid]);
    });
    return null;
}

function auction_buyout(int $pid, int $aid): ?string
{
    $a = auction_get($aid);
    if (!$a || (int)$a['status'] > 1 || auction_end_time($a) < time()) return 'That auction has ended.';
    if ((int)$a['pid'] === $pid) return 'You cannot buy your own listing.';
    $p = player_get($pid);
    $price = (int)$a['buyout'];
    if ($p['silver'] < $price) return 'You do not have enough silver.';
    db_transaction(function () use ($a, $pid, $aid, $price) {
        if ((int)$a['highbidder']) {
            change_silver((int)$a['highbidder'], (int)$a['bid'], false);
        }
        change_silver($pid, -$price, false);
        change_silver((int)$a['pid'], $price, false);
        give_item($pid, (int)$a['iid'], (int)$a['amount'], false);
        db_exec('UPDATE auctions SET status = 3, highbidder = ? WHERE aid = ?', [$pid, $aid]);
    });
    return null;
}

function auction_cancel(int $pid, int $aid): ?string
{
    $a = auction_get($aid);
    if (!$a || (int)$a['pid'] !== $pid) return 'Not your listing.';
    if ((int)$a['status'] > 1) return 'That listing is already closed.';
    if ((int)$a['highbidder']) return 'You cannot cancel a listing that has bids.';
    db_transaction(function () use ($a, $pid, $aid) {
        db_exec('UPDATE auctions SET status = 4 WHERE aid = ?', [$aid]);
        give_item($pid, (int)$a['iid'], (int)$a['amount'], false);
    });
    return null;
}

/** Closes expired auctions. Called from cron. */
function auctions_settle(): int
{
    $n = 0;
    foreach (db_all('SELECT * FROM auctions WHERE status < 2') as $a) {
        if (auction_end_time($a) > time()) continue;
        db_transaction(function () use ($a) {
            if ((int)$a['highbidder']) {
                db_exec('UPDATE auctions SET status = 3 WHERE aid = ?', [(int)$a['aid']]);
                change_silver((int)$a['pid'], (int)$a['bid'], false);
                give_item((int)$a['highbidder'], (int)$a['iid'], (int)$a['amount'], false);
            } else {
                db_exec('UPDATE auctions SET status = 4 WHERE aid = ?', [(int)$a['aid']]);
                give_item((int)$a['pid'], (int)$a['iid'], (int)$a['amount'], false);
            }
        });
        $n++;
    }
    return $n;
}

function auctions_open(?int $sellerPid = null): array
{
    if ($sellerPid !== null) {
        return db_all('SELECT a.*, i.name AS item_name, p.name AS seller FROM auctions a JOIN items i ON i.id = a.iid JOIN players p ON p.pid = a.pid WHERE a.status < 2 AND a.pid = ? ORDER BY a.date ASC', [$sellerPid]);
    }
    return db_all('SELECT a.*, i.name AS item_name, i.rarity, p.name AS seller FROM auctions a JOIN items i ON i.id = a.iid JOIN players p ON p.pid = a.pid WHERE a.status < 2 ORDER BY a.date ASC');
}

/** Sort options for the auction browser: key => [label, ORDER BY]. */
const AUCTION_SORTS = [
    'ending'     => ['Ending soonest', 'DATE_ADD(a.date, INTERVAL a.dur HOUR) ASC'],
    'newest'     => ['Newest', 'a.date DESC'],
    'price_asc'  => ['Buyout: low to high', 'a.buyout ASC'],
    'price_desc' => ['Buyout: high to low', 'a.buyout DESC'],
    'bid_asc'    => ['Bid: low to high', 'a.bid ASC'],
    'rarity'     => ['Rarity', 'i.rarity DESC, a.buyout ASC'],
];

/**
 * Open auctions matching the browser filters.
 *   $f: q (name contains), slot, rarity, max (buyout <=), usable (level), sort
 * Returns [rows, total].
 */
function auctions_search(array $f, int $page = 1, int $perPage = 24): array
{
    $where = ['a.status < 2', 'DATE_ADD(a.date, INTERVAL a.dur HOUR) > NOW()'];
    $args = [];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = 'i.name LIKE ?';
        $args[] = '%' . addcslashes($q, '%_\\') . '%';
    }
    if (!empty($f['slot']) && ctype_digit((string)$f['slot']) && isset(SLOT_NAMES[(int)$f['slot']])) {
        $where[] = 'i.slot = ?';
        $args[] = (int)$f['slot'];
    }
    if (isset($f['rarity']) && ctype_digit((string)$f['rarity']) && isset(RARITY_NAMES[(int)$f['rarity']])) {
        $where[] = 'i.rarity = ?';
        $args[] = (int)$f['rarity'];
    }
    if (!empty($f['max']) && (int)$f['max'] > 0) {
        $where[] = 'a.buyout <= ?';
        $args[] = (int)$f['max'];
    }
    if (!empty($f['usable'])) {
        $where[] = '(i.useaction <> ? OR i.levelreq <= ?)';
        $args[] = USE_WEAR;
        $args[] = (int)$f['usable'];
    }
    $order = AUCTION_SORTS[$f['sort'] ?? ''][1] ?? AUCTION_SORTS['ending'][1];
    $from = 'FROM auctions a JOIN items i ON i.id = a.iid JOIN players p ON p.pid = a.pid WHERE ' . implode(' AND ', $where);
    $total = (int)db_val("SELECT COUNT(*) $from", $args);
    $page = max(1, $page);
    $rows = db_all(
        "SELECT a.*, i.name AS item_name, i.rarity, i.slot, p.name AS seller $from ORDER BY $order, a.aid ASC LIMIT ? OFFSET ?",
        array_merge($args, [$perPage, ($page - 1) * $perPage])
    );
    return [$rows, $total];
}

// ===========================================================================
// Raids (world boss)
// ===========================================================================
function raid_current(): ?array
{
    $r = db_row("SELECT * FROM raids WHERE kind = 'world' AND status = 'active' ORDER BY id DESC LIMIT 1");
    if ($r) {
        if (strtotime($r['ends_at']) < time()) {
            db_exec("UPDATE raids SET status = 'expired' WHERE id = ?", [(int)$r['id']]);
            return raid_spawn();
        }
        return $r;
    }
    $last = db_row("SELECT * FROM raids WHERE kind = 'world' ORDER BY id DESC LIMIT 1");
    if ($last && $last['status'] !== 'active' && strtotime($last['ended_at'] ?? $last['ends_at']) + 3600 > time()) {
        return null; // cooldown between bosses
    }
    return raid_spawn();
}

/** Spawns a world boss sized to the active player base. */
function raid_spawn(): ?array
{
    $avg = (int)db_val('SELECT COALESCE(ROUND(AVG(level)),10) FROM players WHERE is_bot = 0 AND last_seen > ?', [time() - 86400 * 14]);
    $avg = max(10, $avg);
    $boss = db_row('SELECT * FROM enemies WHERE is_boss = 1 AND level <= ? ORDER BY level DESC, RAND() LIMIT 1', [$avg + 10])
        ?: db_row('SELECT * FROM enemies WHERE is_boss = 1 ORDER BY level ASC LIMIT 1');
    if (!$boss) return null;
    $active = max(5, (int)db_val('SELECT COUNT(*) FROM players WHERE is_bot = 0 AND last_seen > ?', [time() - 86400 * 7]));
    $hp = (int)$boss['hp'] * max(3, min(40, $active));
    db_exec("INSERT INTO raids (kind, boss_eid, max_hp, hp, started_at, ends_at, status) VALUES ('world', ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 3 DAY), 'active')", [(int)$boss['eid'], $hp, $hp]);
    return db_row('SELECT * FROM raids WHERE id = ?', [db_insert_id()]);
}

// ---------------------------------------------------------------------------
// Scheduled raid events (RAID_EVENTS in balance.php)
// ---------------------------------------------------------------------------

/**
 * Event slots overlapping [$from, $to] (unix timestamps), soonest first.
 * Each slot: ['kind', 'start', 'end'] with start/end as unix timestamps.
 */
function raid_event_slots(int $from, int $to): array
{
    $tz = new DateTimeZone(RAID_EVENT_TZ);
    $slots = [];
    $day = (new DateTimeImmutable('@' . ($from - 86400)))->setTimezone($tz)->setTime(0, 0);
    $lastDay = (new DateTimeImmutable('@' . $to))->setTimezone($tz)->setTime(0, 0);
    for (; $day <= $lastDay; $day = $day->modify('+1 day')) {
        $dow = (int)$day->format('N');
        foreach (RAID_EVENTS as $kind => $ev) {
            if ($ev['days'] !== null && !in_array($dow, $ev['days'], true)) continue;
            foreach ($ev['times'] as $hm) {
                [$h, $m] = array_map('intval', explode(':', $hm));
                $start = $day->setTime($h, $m)->getTimestamp();
                $end = $start + $ev['minutes'] * 60;
                if ($end > $from && $start <= $to) {
                    $slots[] = ['kind' => $kind, 'start' => $start, 'end' => $end];
                }
            }
        }
    }
    usort($slots, fn($a, $b) => $a['start'] <=> $b['start']);
    return $slots;
}

/** The next event slot that has not started yet. */
function raid_event_next(): ?array
{
    $now = time();
    foreach (raid_event_slots($now, $now + 86400 * 8) as $s) {
        if ($s['start'] > $now) return $s;
    }
    return null;
}

/** Spawns any event whose slot is running now and expires finished ones. Safe to call often. */
function raid_events_tick(): void
{
    db_exec("UPDATE raids SET status = 'expired', ended_at = ends_at WHERE kind <> 'world' AND status = 'active' AND ends_at < NOW()");
    $now = time();
    foreach (raid_event_slots($now, $now) as $s) {
        if ($s['start'] <= $now && $now < $s['end']) {
            raid_event_spawn($s['kind'], $s['start'], $s['end']);
        }
    }
}

/** Active event raids, soonest-ending first. */
function raid_events_active(): array
{
    static $memo = null;
    if ($memo === null) {
        raid_events_tick();
        $memo = db_all("SELECT * FROM raids WHERE kind <> 'world' AND status = 'active' AND ends_at > NOW() ORDER BY ends_at ASC");
    }
    return $memo;
}

/** Most recent event raid that has finished (slain or escaped). */
function raid_event_last(): ?array
{
    return db_row("SELECT * FROM raids WHERE kind <> 'world' AND status <> 'active' ORDER BY scheduled_for DESC LIMIT 1");
}

/** Creates the boss for one event slot, once. Returns the raid row. */
function raid_event_spawn(string $kind, int $start, int $end): ?array
{
    $slot = gmdate('Y-m-d H:i:s', $start);
    $existing = db_row('SELECT * FROM raids WHERE kind = ? AND scheduled_for = ?', [$kind, $slot]);
    if ($existing) return $existing;
    $ev = RAID_EVENTS[$kind];

    // Size the fight to the people who actually play: recent humans, else anyone.
    $raiders = db_all('SELECT pid, level FROM players WHERE is_bot = 0 AND last_seen > ? ORDER BY last_seen DESC LIMIT 25', [time() - 86400 * 7]);
    if (!$raiders) {
        $raiders = db_all('SELECT pid, level FROM players ORDER BY level DESC LIMIT 25');
    }
    $avg = $raiders ? (int)round(array_sum(array_column($raiders, 'level')) / count($raiders)) : 10;
    $target = max(5, $avg + $ev['level_up']);
    $boss = db_row('SELECT * FROM enemies WHERE is_boss = 1 AND level <= ? ORDER BY level DESC, RAND() LIMIT 1', [$target])
        ?: db_row('SELECT * FROM enemies WHERE is_boss = 1 ORDER BY level ASC LIMIT 1');
    if (!$boss) return null;
    $boss = enemy_get((int)$boss['eid']);

    $strike = raid_estimate_strike($boss, array_map('intval', array_column($raiders, 'pid')));
    // Sized purely from expected damage, so it takes about $ev['raiders'] typical players.
    $hp = max(500, (int)round($strike * $ev['strikes'] * $ev['raiders']));

    $created = db_exec(
        "INSERT IGNORE INTO raids (kind, scheduled_for, boss_eid, max_hp, hp, started_at, ends_at, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'active')",
        [$kind, $slot, (int)$boss['eid'], $hp, $hp, $slot, gmdate('Y-m-d H:i:s', $end)]
    );
    if ($created) {
        chat_system('⚔ ' . $ev['label'] . ' has begun: ' . $boss['name'] . ' (Lv ' . $boss['level'] . ') has appeared! You have ' . $ev['minutes'] . ' minutes to bring it down.');
    }
    return db_row('SELECT * FROM raids WHERE kind = ? AND scheduled_for = ?', [$kind, $slot]);
}

/** Average damage of one raid strike (three blows at 150%) by these players against $boss. */
function raid_estimate_strike(array $boss, array $pids): float
{
    $samples = [];
    foreach (array_slice($pids, 0, 25) as $pid) {
        $p = player_get($pid);
        if (!$p) continue;
        $sum = 0;
        for ($i = 0; $i < 30; $i++) {
            [$d] = roll_damage($p, $boss, 1.5);
            $sum += $d;
        }
        $samples[] = 3 * $sum / 30;
    }
    if (!$samples) return 3 * max(1, (int)$boss['level']) * 2;
    sort($samples);
    // Median: one over-geared player shouldn't make the boss unkillable for everyone else.
    $n = count($samples);
    return $n % 2 ? $samples[intdiv($n, 2)] : ($samples[$n / 2 - 1] + $samples[$n / 2]) / 2;
}

function raid_label(array $raid): string
{
    return RAID_EVENTS[$raid['kind']]['label'] ?? 'World boss';
}

/** A timestamp formatted in the raid event time zone, e.g. "Sat 21:00". */
function raid_event_time(int $ts, string $format = 'D H:i'): string
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(RAID_EVENT_TZ))->format($format);
}

function raid_leaderboard(int $raidId, int $limit = 10): array
{
    return db_all('SELECT rd.*, p.name FROM raid_damage rd JOIN players p ON p.pid = rd.pid WHERE rd.raid_id = ? ORDER BY rd.dmg DESC LIMIT ?', [$raidId, $limit]);
}

/** Strikes a raid boss. With no $raidId, strikes the world boss. */
function raid_attack(int $pid, ?int $raidId = null): ?string
{
    if ($raidId === null) {
        $raid = raid_current();
    } else {
        raid_events_tick();
        $raid = db_row("SELECT * FROM raids WHERE id = ? AND status = 'active' AND ends_at > NOW()", [$raidId]);
    }
    if (!$raid) {
        log_line($raidId === null ? 'No boss is roaming right now. Check back soon.' : 'That raid is over.', 'warning');
        return null;
    }
    $p = player_get($pid);
    $boss = enemy_get((int)$raid['boss_eid']);
    if ($p['energy'] < ENERGY_RAID) {
        log_line('You need ' . ENERGY_RAID . ' energy to strike the boss.', 'warning');
        return null;
    }
    if ($p['hp'] <= 0) {
        log_line('You are unconscious.', 'warning');
        return null;
    }
    $total = 0;
    for ($i = 0; $i < 3; $i++) {
        [$d, $f] = roll_damage($p, $boss, 1.5);
        $total += $d;
        log_line('You strike the ' . enemy_tag($boss) . ' for <b class="dmg">' . $d . '</b>' . (in_array('crit', $f) ? ' <em class="crit">critical!</em>' : '') . '.', 'player-hit');
    }
    [$bd] = roll_damage($boss, $p, 0.8);
    log_line('The ' . e($boss['name']) . ' lashes back for <b class="dmg-in">' . $bd . '</b>.', 'enemy-hit');
    change_hp($pid, -$bd);
    change_energy($pid, -ENERGY_RAID);
    db_exec('INSERT INTO raid_damage (raid_id, pid, dmg, hits) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE dmg = dmg + VALUES(dmg), hits = hits + 1', [(int)$raid['id'], $pid, $total]);
    db_exec('UPDATE raids SET hp = GREATEST(0, hp - ?) WHERE id = ?', [$total, (int)$raid['id']]);
    $remaining = (int)db_val('SELECT hp FROM raids WHERE id = ?', [(int)$raid['id']]);
    log_line('Total damage this strike: <b>' . number_format($total) . '</b>. Boss HP remaining: ' . number_format($remaining) . '.', 'info');
    touch_player($pid);
    if ($remaining <= 0) {
        raid_finish((int)$raid['id']);
    }
    return 'ok';
}

/** Distributes rewards once the boss is dead. Event raids pay more (RAID_EVENTS[...]['rewards']). */
function raid_finish(int $raidId): void
{
    $n = db_exec("UPDATE raids SET status = 'slain', ended_at = NOW() WHERE id = ? AND status = 'active'", [$raidId]);
    if ($n === 0) return;
    $raid = db_row('SELECT * FROM raids WHERE id = ?', [$raidId]);
    $boss = enemy_get((int)$raid['boss_eid']);
    $mult = (float)(RAID_EVENTS[$raid['kind']]['rewards'] ?? 1);
    $weekly = $raid['kind'] === 'weekly';
    $rows = db_all('SELECT * FROM raid_damage WHERE raid_id = ? ORDER BY dmg DESC', [$raidId]);
    $totalDmg = max(1, array_sum(array_column($rows, 'dmg')));
    $pot = 400 * $boss['level'] * count($rows) * $mult;
    $rank = 0;
    foreach ($rows as $row) {
        $rank++;
        $pid = (int)$row['pid'];
        $share = (int)round($pot * (int)$row['dmg'] / $totalDmg + 100 * $boss['level'] * $mult);
        change_silver($pid, $share, false);
        $xp = (int)round((enemy_xp($boss) * (int)$row['dmg'] / $totalDmg + 20 * $boss['level']) * $mult);
        db_exec('UPDATE players SET exp = exp + ? WHERE pid = ?', [$xp, $pid]);
        if ($rank === 1) {
            give_item($pid, item_id_by_key('crate_gilded'), $weekly ? 2 : 1, false);
            give_item($pid, item_id_by_key('key_cache'), $weekly ? 3 : 2, false);
        } elseif ($rank <= 3) {
            give_item($pid, item_id_by_key($weekly ? 'crate_gilded' : 'crate_void'), 1, false);
            give_item($pid, item_id_by_key('key_cache'), $weekly ? 2 : 1, false);
        } elseif ($rank <= 10) {
            give_item($pid, item_id_by_key('crate_void'), 1, false);
            if ($weekly) give_item($pid, item_id_by_key('key_cache'), 1, false);
        } else {
            give_item($pid, item_id_by_key(CRATE_TIERS[crate_tier_for_level($boss['level'])]['key']), 1, false);
            if ($weekly) give_item($pid, item_id_by_key('key_cache'), 1, false);
        }
    }
    log_line('<b>The ' . enemy_tag($boss) . ' has been slain!</b> Rewards have been handed out to every raider.', 'win');
    if ($raid['kind'] !== 'world') {
        $top = $rows ? (string)db_val('SELECT name FROM players WHERE pid = ?', [(int)$rows[0]['pid']]) : '';
        chat_system('🏆 ' . raid_label($raid) . ': ' . $boss['name'] . ' has been slain by ' . count($rows) . ' ' . (count($rows) === 1 ? 'raider' : 'raiders') . ($top !== '' ? '. Top damage: ' . $top . '.' : '.'));
    }
}

// ===========================================================================
// Time helpers
// ===========================================================================
function time_until(int $ts): string
{
    $diff = $ts - time();
    if ($diff <= 0) return 'now';
    $d = intdiv($diff, 86400);
    $h = intdiv($diff % 86400, 3600);
    $m = intdiv($diff % 3600, 60);
    $s = $diff % 60;
    if ($d) return $d . 'd ' . $h . 'h';
    if ($h) return $h . 'h ' . $m . 'm';
    if ($m) return $m . 'm ' . $s . 's';
    return $s . 's';
}

function time_ago(int $ts): string
{
    $diff = max(0, time() - $ts);
    foreach ([31536000 => 'year', 2592000 => 'month', 86400 => 'day', 3600 => 'hour', 60 => 'minute'] as $secs => $label) {
        if ($diff >= $secs) {
            $n = (int)floor($diff / $secs);
            return $n . ' ' . $label . ($n > 1 ? 's' : '') . ' ago';
        }
    }
    return 'just now';
}
