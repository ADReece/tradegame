<?php
/**
 * Admin tool: credit gold to a player (for support cases, promotions, testing).
 *   php bin/grant-gold.php <player name> <amount>
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
if (!IS_CLI) exit('CLI only');
[$script, $name, $amount] = array_pad($argv, 3, null);
$p = $name ? player_by_name($name) : null;
if (!$p || !is_numeric($amount)) exit("Usage: php bin/grant-gold.php <player name> <amount>\n");
change_gold((int)$p['pid'], (int)$amount, false);
echo "Granted $amount gold to {$p['name']}.\n";
