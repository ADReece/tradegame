<?php
/**
 * Modernisation schema: wider columns, hashed passwords, trinket slot, item
 * effects, crates, gold orders, raids. Also re-curves every player's XP.
 */

// Character set: the original dump is latin1.
foreach (['attacklog', 'auctions', 'enemies', 'events', 'items', 'players', 'players-equipped', 'players-inventory', 'shop'] as $t) {
    if (db_val('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])) {
        db()->query("ALTER TABLE `$t` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
}

// players --------------------------------------------------------------------
modify_column('players', 'pass', 'VARCHAR(255) NOT NULL');
modify_column('players', 'email', 'VARCHAR(190) NOT NULL');
modify_column('players', 'name', 'VARCHAR(20) NOT NULL');
modify_column('players', 'joindate', 'VARCHAR(15) NOT NULL DEFAULT \'\'');
add_column('players', 'dust', 'INT NOT NULL DEFAULT 0');
add_column('players', 'crate_pity', 'INT NOT NULL DEFAULT 0');
add_column('players', 'last_seen', 'INT NULL');
add_column('players', 'last_daily', 'DATE NULL');
add_column('players', 'is_bot', 'TINYINT NOT NULL DEFAULT 0');
add_column('players', 'created_at', 'DATETIME NULL');
add_column('players', 'last_regen', 'INT NULL');
db_exec("UPDATE players SET is_bot = 1 WHERE email REGEXP '^[0-9]+$'");
db_exec('UPDATE players SET created_at = FROM_UNIXTIME(joindate) WHERE created_at IS NULL AND joindate REGEXP \'^[0-9]+$\'');

// Re-curve experience: the old exponential curve made level 35+ impossible.
foreach (db_all('SELECT pid, level, exp FROM players') as $p) {
    $req = xp_for_level(max(1, (int)$p['level']));
    db_exec('UPDATE players SET reqxp = ?, exp = LEAST(exp, ?) WHERE pid = ?', [$req, $req - 1, (int)$p['pid']]);
}
// Bring stored caps up to the new training caps where the old game had left them.
db_exec('UPDATE players SET hp = LEAST(hp, maxhp), energy = LEAST(energy, maxenergy)');

// players-equipped -----------------------------------------------------------
add_column('players-equipped', 'trinketslot', 'INT NULL');
// Make sure every player has an equipment row.
db_exec('INSERT INTO `players-equipped` (id) SELECT p.pid FROM players p LEFT JOIN `players-equipped` e ON e.id = p.pid WHERE e.id IS NULL');

// items ----------------------------------------------------------------------
modify_column('items', 'name', 'VARCHAR(60) NOT NULL');
add_column('items', 'key', 'VARCHAR(40) NULL');
add_column('items', 'effects', 'TEXT NULL');
add_column('items', 'description', 'VARCHAR(255) NULL');
add_column('items', 'source', "VARCHAR(10) NOT NULL DEFAULT 'drop'");
add_column('items', 'crate_tier', 'TINYINT NULL');
if (!index_exists('items', 'items_key')) {
    db()->query('ALTER TABLE items ADD UNIQUE INDEX items_key (`key`)');
}
db_exec("UPDATE items SET name = TRIM(name)");
db_exec("UPDATE items SET `key` = 'bronze_sword' WHERE id = 1 AND `key` IS NULL");
db_exec("UPDATE items SET `key` = 'bronze_shield' WHERE id = 2 AND `key` IS NULL");
db_exec("UPDATE items SET `key` = 'bronze_armour' WHERE id = 3 AND `key` IS NULL");
db_exec("UPDATE items SET `key` = 'potion_hp', rarity = 0, effects = ?, description = 'A bitter red draught.', source = 'shop' WHERE id = 8", [json_encode(['hp_pct' => 35])]);
db_exec("UPDATE items SET `key` = 'potion_energy', name = 'Energy Potion', rarity = 0, effects = ?, description = 'Fizzes on the tongue.', source = 'shop' WHERE id = 12", [json_encode(['energy' => 40])]);
db_exec("UPDATE items SET source = 'both', crate_tier = 1 WHERE slot = 4 AND source = 'drop'");
db_exec("UPDATE items SET name = 'Mithril Armour' WHERE id = 16");
db_exec("UPDATE items SET name = 'Iron Armour' WHERE id = 23");

// enemies --------------------------------------------------------------------
modify_column('enemies', 'name', 'VARCHAR(60) NOT NULL');
add_column('enemies', 'zone', 'VARCHAR(40) NULL');
add_column('enemies', 'is_boss', 'TINYINT NOT NULL DEFAULT 0');
db_exec("UPDATE enemies SET name = TRIM(name)");
db_exec("UPDATE enemies SET name = 'Heretic' WHERE name = 'Heratic'");
db_exec("UPDATE enemies SET name = 'King''s Regent' WHERE name = 'King''s Regant'");
db_exec("UPDATE enemies SET name = 'Malevolent Spirit', is_boss = 1 WHERE name = 'Malevolant Spirit'");
db_exec("UPDATE enemies SET zone = CASE WHEN level <= 8 THEN 'Greenwood Fringe' WHEN level <= 16 THEN 'Thornmarsh' ELSE 'Ashen Catacombs' END WHERE zone IS NULL");

// auctions -------------------------------------------------------------------
modify_column('auctions', 'highbidder', 'INT NOT NULL DEFAULT 0');
db_exec('UPDATE auctions SET highbidder = 0 WHERE highbidder IS NULL');

// New tables -----------------------------------------------------------------
db()->query('CREATE TABLE IF NOT EXISTS crate_openings (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pid INT NOT NULL,
  crate_id INT NOT NULL,
  item_id INT NOT NULL,
  rarity TINYINT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (rarity, id),
  INDEX (pid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

db()->query("CREATE TABLE IF NOT EXISTS gold_orders (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pid INT NOT NULL,
  package VARCHAR(20) NOT NULL,
  gold INT NOT NULL,
  amount INT NOT NULL,
  currency VARCHAR(3) NOT NULL,
  provider VARCHAR(20) NOT NULL,
  provider_ref VARCHAR(120) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at DATETIME NULL,
  INDEX (pid), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

db()->query("CREATE TABLE IF NOT EXISTS raids (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  boss_eid INT NOT NULL,
  max_hp BIGINT NOT NULL,
  hp BIGINT NOT NULL,
  started_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

db()->query('CREATE TABLE IF NOT EXISTS raid_damage (
  raid_id INT NOT NULL,
  pid INT NOT NULL,
  dmg BIGINT NOT NULL DEFAULT 0,
  hits INT NOT NULL DEFAULT 0,
  PRIMARY KEY (raid_id, pid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// Indexes that the old schema lacked.
if (!index_exists('players-inventory', 'inv_pid_item')) {
    db()->query('ALTER TABLE `players-inventory` ADD INDEX inv_pid_item (pid, item)');
}
if (!index_exists('attacklog', 'log_parties')) {
    db()->query('ALTER TABLE attacklog ADD INDEX log_parties (attacker, defender, time)');
}
if (!index_exists('enemies', 'enemy_pick')) {
    db()->query('ALTER TABLE enemies ADD INDEX enemy_pick (level, rarity, is_boss)');
}
if (!index_exists('items', 'item_pick')) {
    db()->query('ALTER TABLE items ADD INDEX item_pick (source, rarity, slot, levelreq)');
}
