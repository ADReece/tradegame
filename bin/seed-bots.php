<?php
/**
 * Creates wandering bot players that hunt and fight on the hourly cron.
 *   php bin/seed-bots.php [count=20] [minLevel=1] [maxLevel=30]
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
if (!IS_CLI) exit('CLI only');

$count = (int)($argv[1] ?? 20);
$min = max(1, (int)($argv[2] ?? 1));
$max = max($min, (int)($argv[3] ?? 30));
$names = ['Catalonia', 'Estoran', 'Jiovitus', 'Retor', 'RetroBoi', 'IcedUp', 'Forthewin', 'Live2Win', 'PaulStanley', 'Itried', 'DropBass', 'Herewego', 'MagicMan', 'UniverseMan', 'Starfish', 'Grimble', 'Varka', 'Oswin', 'Tamsin', 'Brannoc', 'Ysolde', 'Quill', 'Marrow', 'Sable', 'Thistle'];
$made = 0;
for ($i = 0; $i < $count; $i++) {
    $name = $names[array_rand($names)] . mt_rand(10, 999);
    if (db_val('SELECT COUNT(*) FROM players WHERE name = ?', [$name])) continue;
    $level = mt_rand($min, $max);
    $atk = mt_rand(max(1, (int)($level * 0.6)), $level + 1);
    $def = mt_rand(max(1, (int)($level * 0.6)), $level + 1);
    $maxhp = 100 + 10 * mt_rand(0, $level);
    $silver = mt_rand(50 * $level, 400 * $level);
    db_exec('INSERT INTO players (joindate, email, name, pass, level, reqxp, atk, def, maxhp, hp, silver, is_bot, created_at, last_seen) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,NOW(),?)', [
        (string)time(), (string)mt_rand(100000, 999999), $name, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        $level, xp_for_level($level), $atk, $def, $maxhp, $maxhp, $silver, time(),
    ]);
    $pid = db_insert_id();
    db_exec('INSERT INTO `players-equipped` (id) VALUES (?)', [$pid]);
    foreach ([SLOT_WEAPON, SLOT_SHIELD, SLOT_ARMOUR] as $slot) {
        $item = db_row("SELECT id FROM items WHERE slot = ? AND source = 'drop' AND rarity <= 3 AND levelreq <= ? ORDER BY levelreq DESC, RAND() LIMIT 1", [$slot, min($atk, $def)]);
        if ($item) {
            give_item($pid, (int)$item['id'], 1, false);
            use_item($pid, (int)$item['id']);
            take_log();
        }
    }
    $made++;
    echo "Created $name (level $level)\n";
}
echo "$made bots created.\n";
