<?php
/**
 * Run every minute:  * * * * * php /path/to/tradeGame/includes/cron_jobs/cron_minute.php
 * Regenerates health and energy, settles finished auctions, clears expired shields,
 * and starts/ends scheduled raid events on time.
 */
require dirname(__DIR__) . '/bootstrap.php';
if (!IS_CLI) exit('CLI only');

// Regeneration for everyone (players also tick lazily on page load).
foreach (db_all('SELECT pid FROM players') as $row) {
    regen_tick((int)$row['pid']);
}

db_exec('UPDATE players SET shield_expires = NULL WHERE shield_expires IS NOT NULL AND shield_expires <= ?', [time()]);
$settled = auctions_settle();
raid_events_tick();
$live = db_val("SELECT GROUP_CONCAT(kind) FROM raids WHERE kind <> 'world' AND status = 'active'");
echo 'regen ok, auctions settled: ' . $settled . ', raid events live: ' . ($live ?: 'none') . "\n";
