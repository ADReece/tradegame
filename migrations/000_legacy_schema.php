<?php
/**
 * Base schema from the original 2019 game (structure of tradeGame.sql, no data).
 *
 * 001_schema only ALTERs these tables, so a fresh install needs them created
 * first. Every statement is CREATE TABLE IF NOT EXISTS: on a database that
 * already has them (imported from tradeGame.sql, or an existing install that
 * applied 001/002 before this file existed) this migration changes nothing.
 * Charset is latin1 to match the dump; 001_schema converts to utf8mb4.
 *
 * One piece of data is carried over: the starter kit. register_player() gives
 * every new character the items keyed bronze_sword/bronze_shield/bronze_armour,
 * and 001_schema assigns those keys to legacy item ids 1-3. 002_content does not
 * create a keyed Bronze Shield or Bronze Armour, so on a fresh install the kit
 * would be missing. When the items table is empty, seed those three rows exactly
 * as tradeGame.sql has them.
 */

db()->query("CREATE TABLE IF NOT EXISTS `attacklog` (
  `id` int NOT NULL AUTO_INCREMENT,
  `time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `attacker` int NOT NULL,
  `defender` int NOT NULL,
  `winner` int NOT NULL,
  `damagetaken` int NOT NULL,
  `damagedone` int NOT NULL,
  `silver` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `auctions` (
  `aid` int NOT NULL AUTO_INCREMENT,
  `pid` int NOT NULL,
  `iid` int NOT NULL,
  `amount` int NOT NULL,
  `date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `dur` int NOT NULL,
  `highbidder` int DEFAULT NULL,
  `bid` int NOT NULL,
  `buyout` int NOT NULL,
  `status` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`aid`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `enemies` (
  `eid` int NOT NULL AUTO_INCREMENT,
  `name` varchar(32) NOT NULL,
  `level` int NOT NULL,
  `hp` int NOT NULL,
  `atk` int NOT NULL,
  `def` int NOT NULL,
  `expdrop` int NOT NULL,
  `rarity` int NOT NULL,
  `image` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`eid`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `events` (
  `id` int NOT NULL AUTO_INCREMENT,
  `event` int NOT NULL,
  `logfile` int NOT NULL,
  `starttime` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `bossid` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL,
  `rarity` int NOT NULL COMMENT '0 = consumable, 1 = common, 2 = uncommon, 3 = rare, 4 = epic, 5 = legendary, 6 = otherworldly',
  `slot` int NOT NULL COMMENT '1 = weapon, 2 = shield, 3 = armor, 4 = pet, 5 = use',
  `levelreq` int NOT NULL,
  `atkup` int NOT NULL,
  `defup` int NOT NULL,
  `hpup` int NOT NULL,
  `useaction` int NOT NULL COMMENT '1 - wear, 2 - consume',
  `img` varchar(100) DEFAULT NULL COMMENT 'path',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `players` (
  `pid` int NOT NULL AUTO_INCREMENT,
  `joindate` varchar(15) NOT NULL,
  `email` varchar(22) NOT NULL,
  `name` varchar(10) NOT NULL,
  `pass` varchar(32) NOT NULL,
  `level` int NOT NULL DEFAULT '1',
  `exp` int NOT NULL DEFAULT '0',
  `reqxp` int NOT NULL DEFAULT '11',
  `rating` int NOT NULL DEFAULT '500',
  `maxhp` int NOT NULL DEFAULT '100',
  `hp` int NOT NULL DEFAULT '100',
  `maxenergy` int NOT NULL DEFAULT '100',
  `energy` int NOT NULL DEFAULT '100',
  `atk` int NOT NULL DEFAULT '1',
  `def` int NOT NULL DEFAULT '1',
  `silver` int NOT NULL DEFAULT '0',
  `gold` int NOT NULL DEFAULT '0',
  `shield_expires` int DEFAULT NULL,
  PRIMARY KEY (`pid`),
  UNIQUE KEY `name` (`name`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `players-equipped` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT 'same as players(pid)',
  `weaponslot` int DEFAULT NULL,
  `shieldslot` int DEFAULT NULL,
  `armorslot` int DEFAULT NULL,
  `petslot` int DEFAULT NULL,
  `effectslot` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `players-inventory` (
  `id` int NOT NULL AUTO_INCREMENT,
  `pid` int NOT NULL,
  `item` int NOT NULL,
  `amount` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

db()->query("CREATE TABLE IF NOT EXISTS `shop` (
  `id` int NOT NULL,
  `item` int NOT NULL,
  `stock` int NOT NULL,
  `price` int NOT NULL,
  `levelreq` int NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1");

if (!(int)db_val('SELECT COUNT(*) FROM items')) {
    db()->query("INSERT IGNORE INTO `items` (`id`, `name`, `rarity`, `slot`, `levelreq`, `atkup`, `defup`, `hpup`, `useaction`, `img`) VALUES
      (1, 'Bronze Sword', 1, 1, 1, 1, 0, 0, 1, NULL),
      (2, 'Bronze Shield', 1, 2, 1, 0, 1, 1, 1, NULL),
      (3, 'Bronze Armour', 1, 3, 1, 0, 2, 2, 1, NULL)");
}
