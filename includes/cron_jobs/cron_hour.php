<?php
/**
 * Run hourly:  0 * * * * php /path/to/tradeGame/includes/cron_jobs/cron_hour.php
 * Wandering bots hunt and raid players; a world boss is spawned if none is active;
 * old chat messages are pruned.
 */
require dirname(__DIR__) . '/bootstrap.php';
if (!IS_CLI) exit('CLI only');

$bots = db_all('SELECT pid, level FROM players WHERE is_bot = 1 ORDER BY RAND() LIMIT 10');
foreach ($bots as $bot) {
    $pid = (int)$bot['pid'];
    for ($i = 0; $i < 3; $i++) {
        $e = select_enemy((int)$bot['level']);
        if ($e) hunt($pid, $e['eid']);
        take_log();
    }
    $target = db_row('SELECT pid FROM players WHERE pid <> ? AND ABS(level - ?) <= ? AND (shield_expires IS NULL OR shield_expires < ?) ORDER BY RAND() LIMIT 1', [$pid, (int)$bot['level'], PVP_LEVEL_RANGE, time()]);
    if ($target) {
        pvp_attack($pid, (int)$target['pid']);
        take_log();
    }
}
$raid = raid_current();
$pruned = chat_prune();
echo 'bots: ' . count($bots) . ', raid: ' . ($raid ? 'active #' . $raid['id'] : 'cooldown') . ', chat pruned: ' . $pruned . "\n";
