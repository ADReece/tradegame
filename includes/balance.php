<?php
/**
 * Game balance: every number that shapes progression lives here.
 *
 * The curves are written so that a player wearing gear of their own level
 * wins roughly three in four fights against a common enemy of their level,
 * at level 5 and at level 100 alike.
 */

const RARITY_NAMES = [
    0 => 'Consumable',
    1 => 'Common',
    2 => 'Uncommon',
    3 => 'Rare',
    4 => 'Epic',
    5 => 'Legendary',
    6 => 'Mythic',
];

const RARITY_KEYS = [0 => 'consumable', 1 => 'common', 2 => 'uncommon', 3 => 'rare', 4 => 'epic', 5 => 'legendary', 6 => 'mythic'];

/** Item slots. */
const SLOT_WEAPON = 1;
const SLOT_SHIELD = 2;
const SLOT_ARMOUR = 3;
const SLOT_PET = 4;
const SLOT_USE = 5;
const SLOT_TRINKET = 6;
const SLOT_CRATE = 7;
const SLOT_KEY = 8;

const SLOT_NAMES = [
    1 => 'Weapon', 2 => 'Shield', 3 => 'Armour', 4 => 'Pet', 5 => 'Consumable',
    6 => 'Trinket', 7 => 'Crate', 8 => 'Key',
];

/** Column in players-equipped for each wearable slot. */
const SLOT_COLUMNS = [
    1 => 'weaponslot', 2 => 'shieldslot', 3 => 'armorslot', 4 => 'petslot', 5 => 'effectslot', 6 => 'trinketslot',
];

/** Item use actions. */
const USE_WEAR = 1;
const USE_CONSUME = 2;
const USE_OPEN = 3; // crates

/** Energy costs. */
const ENERGY_SEARCH = 2;
const ENERGY_HUNT_WIN = 5;
const ENERGY_HUNT_LOSS = 8;
const ENERGY_PVP = 30;
const ENERGY_RAID = 25;

const LEVEL_CAP = 150;
const PVP_LEVEL_RANGE = 5;
const PVP_SHIELD_SECONDS = 3600;
const PVP_PILLAGE_PCT = 0.15;
const AUCTION_FEE_PCT = 0.05;
const MAX_ROUNDS = 30;

/** Multiplier applied to an enemy's hp, attack and rewards by rarity. */
const ENEMY_RARITY_MULT = [1 => 1.0, 2 => 1.2, 3 => 1.4, 4 => 1.8, 5 => 2.6, 6 => 4.0];

/** Effects keys an item may carry (JSON on items.effects). */
const EFFECT_KEYS = [
    'silver_pct'   => '+%d%% silver from hunts',
    'xp_pct'       => '+%d%% experience',
    'loot_pct'     => '+%d%% loot chance',
    'crit_pct'     => '%d%% critical hit chance',
    'dodge_pct'    => '%d%% chance to dodge',
    'lifesteal_pct'=> 'Heal %d%% of damage dealt',
    'energy_regen' => '+%d energy every regen tick',
    'hp_regen_pct' => '+%d%% HP every regen tick',
    'pvp_def_pct'  => '+%d%% defence when defending',
    'pillage_pct'  => '+%d%% silver stolen in Blood Ranks',
    'hunt_energy'  => '-%d energy per hunt',
    'crate_pct'    => '+%d%% crate drop chance',
];

/** Effects that only consumables use (applied once when drunk, never summed as gear). */
const CONSUME_EFFECT_KEYS = ['hp_pct', 'hp', 'energy', 'gold'];

// ---------------------------------------------------------------------------
// Experience
// ---------------------------------------------------------------------------

/** XP needed to go from $level to $level + 1. */
function xp_for_level(int $level): int
{
    return (int)floor(20 * pow($level, 1.75) + 30 * $level);
}

/** XP granted by an enemy. */
function enemy_xp(array $enemy): int
{
    $base = 8 * pow((int)$enemy['level'], 1.35);
    $mult = ENEMY_RARITY_MULT[(int)$enemy['rarity']] ?? 1;
    return (int)ceil($base * $mult) + (int)$enemy['expdrop'];
}

/** Silver granted by an enemy, before trinket bonuses. */
function enemy_silver(array $enemy): int
{
    $l = (int)$enemy['level'];
    $mult = ENEMY_RARITY_MULT[(int)$enemy['rarity']] ?? 1;
    return (int)round((12 * $l + mt_rand(0, 6 * $l) + 5) * $mult);
}

// ---------------------------------------------------------------------------
// Enemy generation curves (used by the content migration and raid bosses)
// ---------------------------------------------------------------------------
function enemy_stats_for_level(int $level, int $rarity): array
{
    $m = ENEMY_RARITY_MULT[$rarity] ?? 1;
    return [
        'hp'  => (int)max(10, round((15 + 9 * $level + 0.08 * $level * $level) * $m)),
        'atk' => (int)max(1, round(1.5 * $level * (1 + ($m - 1) * 0.35))),
        'def' => (int)max(1, round(1.2 * $level)),
    ];
}

// ---------------------------------------------------------------------------
// Combat
// ---------------------------------------------------------------------------

/**
 * One damage roll from $att to $def. Both are arrays with atk, def, level and
 * an 'effects' map. Returns [damage, flags] where flags lists 'crit'/'dodge'.
 */
function roll_damage(array $att, array $def, float $mult = 1.0): array
{
    $flags = [];
    $ae = $att['effects'] ?? [];
    $de = $def['effects'] ?? [];

    if (($de['dodge_pct'] ?? 0) > 0 && mt_rand(1, 100) <= min(50, (int)$de['dodge_pct'])) {
        return [0, ['dodge']];
    }

    $base = (float)$att['atk'] * mt_rand(90, 110) / 100 + (float)$att['level'];
    $dmg = $base - (float)$def['def'] * 0.35;

    if (($ae['crit_pct'] ?? 0) > 0 && mt_rand(1, 100) <= min(75, (int)$ae['crit_pct'])) {
        $dmg *= 1.6;
        $flags[] = 'crit';
    }
    $dmg = (int)max(1, round($dmg * $mult));
    return [$dmg, $flags];
}

// ---------------------------------------------------------------------------
// Hunting
// ---------------------------------------------------------------------------

/** Level window for enemies found while hunting at $level. */
function hunt_level_window(int $level): array
{
    return [max(1, $level - 4), $level + min(3, 1 + intdiv($level, 8))];
}

/**
 * Rolls the maximum enemy rarity that may appear in a hunt.
 * Returns an int 1..6.
 */
function roll_hunt_rarity(): int
{
    $r = mt_rand(1, 1000);
    if ($r <= 5) return 6;      // 0.5% mythic
    if ($r <= 25) return 5;     // 2%
    if ($r <= 85) return 4;     // 6%
    if ($r <= 220) return 3;    // 13.5%
    if ($r <= 480) return 2;    // 26%
    return 1;
}

/** Chance (0..1) that a defeated enemy drops any loot. */
function loot_chance(int $rarity, array $effects): float
{
    $base = [1 => 0.20, 2 => 0.28, 3 => 0.38, 4 => 0.55, 5 => 0.80, 6 => 1.0][$rarity] ?? 0.2;
    return min(1.0, $base + ($effects['loot_pct'] ?? 0) / 100);
}

/** How many items drop once loot is confirmed. */
function loot_count(int $rarity): int
{
    $r = mt_rand(1, 100);
    $bonus = max(0, $rarity - 3);
    if ($r <= 2 + $bonus * 4) return 3;
    if ($r <= 12 + $bonus * 8) return 2;
    return 1;
}

/**
 * Rolls the rarity of a dropped item, capped at the enemy's own rarity.
 * Weights favour low rarities heavily: a common enemy only ever drops common.
 */
function roll_drop_rarity(int $cap): int
{
    $weights = [1 => 600, 2 => 260, 3 => 100, 4 => 32, 5 => 7, 6 => 1];
    $total = 0;
    foreach ($weights as $r => $w) {
        if ($r <= $cap) $total += $w;
    }
    $roll = mt_rand(1, max(1, $total));
    foreach ($weights as $r => $w) {
        if ($r > $cap) break;
        $roll -= $w;
        if ($roll <= 0) return $r;
    }
    return 1;
}

/** Chance that a defeated enemy drops a crate. */
function crate_chance(int $rarity, array $effects): float
{
    $base = [1 => 0.03, 2 => 0.04, 3 => 0.06, 4 => 0.10, 5 => 0.25, 6 => 0.6][$rarity] ?? 0.03;
    return min(1.0, $base * (1 + ($effects['crate_pct'] ?? 0) / 100));
}

/** Crate tier that an enemy of $level drops. */
function crate_tier_for_level(int $level): int
{
    if ($level >= 60) return 3;
    if ($level >= 25) return 2;
    return 1;
}

// ---------------------------------------------------------------------------
// Training
// ---------------------------------------------------------------------------
const TRAIN_STATS = [
    'atk'       => ['label' => 'Attack',     'step' => 1,  'icon' => 'atk'],
    'def'       => ['label' => 'Defence',    'step' => 1,  'icon' => 'def'],
    'maxhp'     => ['label' => 'Max HP',     'step' => 10, 'icon' => 'hp'],
    'maxenergy' => ['label' => 'Max Energy', 'step' => 5,  'icon' => 'energy'],
];

function train_cap(string $stat, int $level): int
{
    return match ($stat) {
        'atk', 'def' => $level + 2,
        'maxhp' => 100 + 10 * $level,
        'maxenergy' => 100 + 5 * $level,
        default => 0,
    };
}

function train_cost(string $stat, int $current): int
{
    return match ($stat) {
        'atk', 'def' => (int)round(100 * $current * (1 + $current / 25)),
        'maxhp' => (int)round(250 * (($current - 100) / 10 + 1) * (1 + ($current - 100) / 400)),
        'maxenergy' => (int)round(400 * (($current - 100) / 5 + 1) * (1 + ($current - 100) / 200)),
        default => PHP_INT_MAX,
    };
}

// ---------------------------------------------------------------------------
// PvP
// ---------------------------------------------------------------------------
/** Elo-style rating change for the winner (loser loses the same). */
function rating_delta(int $winner, int $loser): int
{
    $expected = 1 / (1 + pow(10, ($loser - $winner) / 400));
    return max(2, (int)round(24 * (1 - $expected)));
}

// ---------------------------------------------------------------------------
// Gacha
// ---------------------------------------------------------------------------
/** Guaranteed Legendary+ after this many openings without one. */
const PITY_THRESHOLD = 40;

/**
 * Crate tiers. Odds are percentages for Uncommon/Rare/Epic/Legendary/Mythic
 * and are displayed on the crates page.
 */
const CRATE_TIERS = [
    1 => ['key' => 'crate_hunter',   'odds' => [2 => 70.0, 3 => 22.0, 4 => 6.0, 5 => 1.6,  6 => 0.4]],
    2 => ['key' => 'crate_warlord',  'odds' => [2 => 60.0, 3 => 27.0, 4 => 9.0, 5 => 3.0,  6 => 1.0]],
    3 => ['key' => 'crate_void',     'odds' => [2 => 50.0, 3 => 30.0, 4 => 13.0, 5 => 5.0, 6 => 2.0]],
    4 => ['key' => 'crate_gilded',   'odds' => [2 => 40.0, 3 => 32.0, 4 => 18.0, 5 => 7.5, 6 => 2.5]],
];

/** Dust gained by salvaging an item of a rarity, and dust cost at the forge. */
const SALVAGE_DUST = [1 => 2, 2 => 5, 3 => 15, 4 => 50, 5 => 200, 6 => 600];
const FORGE_COST = [5 => 1200, 6 => 3500];

/** Gold prices for shop goods. */
const GOLD_PRICES = [
    'key_cache' => [1 => 150, 5 => 650, 12 => 1400],
    'crate_gilded' => [1 => 300, 3 => 800],
    // Energy potions are gold-only (the merchant no longer sells them for silver).
    'potion_energy' => [1 => 10, 5 => 45],
    'potion_energy_greater' => [1 => 25, 5 => 110],
];

/** Gold packages sold for real money (price in minor units, e.g. pence). */
const GOLD_PACKAGES = [
    'pouch'  => ['gold' => 500,  'price' => 499,  'label' => 'Pouch of Gold'],
    'chest'  => ['gold' => 1200, 'price' => 999,  'label' => 'Chest of Gold', 'bonus' => '+20%'],
    'hoard'  => ['gold' => 2800, 'price' => 1999, 'label' => 'Dragon\'s Hoard', 'bonus' => '+40%'],
    'vault'  => ['gold' => 7500, 'price' => 4999, 'label' => 'Royal Vault', 'bonus' => '+50%'],
];

const DAILY_GOLD = 10;

// ---------------------------------------------------------------------------
// Scheduled raid events
// ---------------------------------------------------------------------------
/** Raid event times are wall-clock times in this zone (follows BST). */
const RAID_EVENT_TZ = 'Europe/London';

/**
 * kind => schedule and sizing.
 *   times    wall-clock start times in RAID_EVENT_TZ
 *   days     ISO weekdays (1 = Mon … 7 = Sun) it runs on; null = every day
 *   minutes  how long the boss stays before it escapes
 *   raiders  how many typical active players it should take to kill
 *   strikes  strikes each of those players is expected to land in the window
 *   level_up boss level above the active players' average level
 *   rewards  multiplier on the silver/XP pot
 */
const RAID_EVENTS = [
    'daily' => [
        'label' => 'Daily raid', 'times' => ['12:00', '20:00'], 'days' => null,
        'minutes' => 60, 'raiders' => 7.5, 'strikes' => 8, 'level_up' => 3, 'rewards' => 1.5,
    ],
    'weekly' => [
        'label' => 'Weekly raid', 'times' => ['21:00'], 'days' => [6],
        'minutes' => 120, 'raiders' => 12, 'strikes' => 12, 'level_up' => 10, 'rewards' => 4,
    ],
];

