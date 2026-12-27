<?php

/*
|--------------------------------------------------------------------------
| Game balance
|--------------------------------------------------------------------------
| Every number that shapes progression. The curves are tuned so a player in
| gear of their own level wins about three in four fights against a common
| enemy of their level, at level 5 and at level 100 alike.
*/

return [

    'level_cap' => 150,

    /*
    | Levelling. Each level needs level_mult x (20 L^1.75 + 30 L) experience,
    | so with regeneration at 3 energy a minute you run out of energy at
    | least once every level unless you drink potions. A level-up tops your
    | energy up by level_up_energy_pct% of your maximum (once per level
    | gained) and fully heals you.
    */
    'leveling' => [
        'level_mult' => 3,
        'level_up_energy_pct' => 20,
    ],
    'max_rounds' => 30,
    'pvp_max_rounds' => 50,

    /*
    | PvP blows. Each swing first rolls to hit (better when you out-level the
    | target), then the target may dodge, parry (both: no damage) or block
    | (half damage). Those three scale with the target's defence against the
    | attacker's attack: r = def / (def + atk), 0.5 when they are equal, so
    | chance = base + scale * r. Dodge bonuses from gear add on top.
    */
    'pvp_combat' => [
        'hit_base' => 0.88,
        'hit_per_level' => 0.02,
        'hit_min' => 0.65,
        'hit_max' => 0.97,
        'dodge' => [0.04, 0.12],
        'parry' => [0.03, 0.10],
        'block' => [0.06, 0.20],
        'block_reduction' => 0.5,
        'variance' => [80, 120],
    ],

    'energy' => [
        'search' => 2,
        // A fight costs 10 energy whatever the outcome (pets' hunt_energy bonus lowers it).
        'hunt_win' => 10,
        'hunt_loss' => 10,
        'pvp' => 30,
        'raid' => 25,
    ],

    /* Bots: how many take a turn each run (every 2 minutes), how often they
       list loot on the auction house, buy upgrades there, trade gold, and
       attack (only when they'd win at least min_win_pct% of the time). */
    'bots' => [
        /* Hourly, low levels are split into brackets (1-5, 6-10, ...). A bracket
           with a real player seen in the last active_hours gets new bots until it
           holds min of them, at most per_run at a time. Bots level up and leave. */
        'topup' => ['max_level' => 10, 'bracket' => 5, 'min' => 6, 'active_hours' => 24, 'per_run' => 5],
        // Bots take turns every 2 minutes: this many each run (the ones with a score to settle first).
        'per_tick' => 20,
        // Fights per turn at most (they stop sooner when out of energy or after a loss).
        'hunts' => 5,
        // How often (%) a bot does each of these when it makes sense.
        'energy_potion_pct' => 35,
        'help_pct' => 60,
        'raid_pct' => 80,
        'world_boss_pct' => 25,
        'workshop_pct' => 40,
        'pet_mission_pct' => 70,
        'attack_pct' => 80,
        'player_target_pct' => 60,
        'min_win_pct' => 40,
        'auction_pct' => 40,
        'max_listings' => 2,           // per bot
        'max_listings_total' => 40,    // all bots together, so players' listings aren't buried
        'buy_auction_pct' => 30,
        'exchange_pct' => 40,
        'max_orders' => 2,
        'gold_price' => 150,
        // Dedicated non-PvP Exchange Brokers making a market on the gold exchange
        // every minute (MarketService): a hidden fair price tracks an economy-backed
        // fundamental (starting at gold_price, appreciating growth_pct_per_day,
        // blended with circulating silver-per-gold) scaled by broker gold scarcity
        // (float_gold / broker_gold) ^ scarcity, with smooth per-tick step limits.
        // Each minute refill_pct of the shortfall is minted to the brokers so gold
        // circulates consistently; brokers maintain passive multi-tier ask and bid
        // ladders around fair price and reprice stale quotes.
        'market' => [
            'enabled' => true,
            'brokers' => 4,
            'makers' => 4,
            'takers' => [2, 4],
            'volatility_pct' => 0.4,
            'reversion' => 0.05,
            'max_step_pct' => 1.5,
            'growth_pct_per_day' => 2.0,
            'silver_ratio_weight' => 0.50,
            'jump_per_mille' => 8,
            'jump_pct' => [2, 5],
            'band_pct' => 50,
            'spread_pct' => [1, 4],
            'ask_ladder_pct' => [1, 3, 6, 10],
            'bid_ladder_pct' => [1, 3, 6],
            'reprice_pct' => 4,
            'quote_gold' => [15, 50],
            'quote_minutes' => 15,
            'take_gold' => [3, 20],
            'take_within_pct' => 5,
            'gold_reserve' => 20,
            'silver_reserve' => 2000,
            'broker_seed_silver' => 500_000,
            'float_gold' => 8000,
            'refill_pct' => 0.5,
            'scarcity' => 0.7,
            'strike_below_pct' => 25,
            'strike_per_mille' => 10,
            'strike_pct' => [15, 30],
        ],
        // Chance (%) a bot counters an attack when it can.
        'counter_pct' => 60,
    ],

    /* Hunting never finds a creature you'd have less than this chance (%) to beat
       from full health; a weaker one turns up instead. Checked with check_fights quick fights. */
    'hunt' => ['min_win_pct' => 25, 'check_fights' => 60],

    // Hunting encounters: a wounded enemy waits this long after the last fight,
    // and others can join (party members always; anyone after a call for help).
    'encounters' => [
        'minutes' => 30,
        'max_fighters' => 5,
        // Helpers must deal this share of its health to earn a reward.
        'min_damage_pct' => 10,
    ],

    // Pets have no level requirement: their stats come from their rarity and
    // their own level. Power (atk + def + hp/4) = power_per_level[rarity] x
    // (level + 2), split by each pet's own atk/def/hp shape; Workshop +N
    // applies on top. A pet can't be worn or levelled above its owner's level.
    // New pets arrive 0..new_below levels under their owner. A level takes
    // xp_per_level x the target level of pet experience, earned on missions
    // and by fighting (fight_xp_pct% of your hunts' experience while worn).
    'pets' => [
        'max_level' => 150,
        'power_per_level' => [1 => 1.38, 2 => 1.72, 3 => 2.13, 4 => 2.68, 5 => 3.45, 6 => 4.4],
        'new_below' => 5,
        'xp_per_level' => 30,
        'fight_xp_pct' => 10,
        // Missions: allowed lengths (minutes), how many pets can be away at
        // once, and pet experience per 10 minutes away (x the owner's level / 10, at least 1).
        'mission_minutes' => [30, 60, 120, 240, 480, 720, 1440],
        'max_missions' => 3,
        'xp_per_10_minutes' => 1,
    ],

    // The workshop: upgrade gear from +1 to +15 for gold. An attempt at +N costs
    //   ceil(N x gold_per_level[band N falls in] x rarity_mult[item rarity])
    // so +1..+5 is cheap, +6..+10 much dearer, and Commons far cheaper than
    // Legendaries. Each + adds stat_pct% of the item's base attack,
    // defence and HP (at least 1) and effect_pct% to its bonus effects.
    // Upgraded items are bound to their owner.
    'workshop' => [
        'max_plus' => 15,
        // Band => gold per target level: +1..+5, +6..+10, +11..+15.
        'gold_per_level' => [5 => 1.5, 10 => 4, 15 => 6],
        'rarity_mult' => [1 => 1, 2 => 1.25, 3 => 1.6, 4 => 2.2, 5 => 3, 6 => 4],
        'stat_pct' => 6,
        'effect_pct' => 4,
        // Chance (%) to reach each level.
        'success' => [1 => 95, 2 => 90, 3 => 85, 4 => 78, 5 => 70, 6 => 62, 7 => 54, 8 => 46, 9 => 40, 10 => 34, 11 => 28, 12 => 22, 13 => 16, 14 => 11, 15 => 7],
        // Share (%) of successes that are dramatic: +2 instead of +1.
        'great_pct' => 10,
        // Failing from this level or higher knocks the item down a level.
        'drop_from' => 10,
        // Reaching each of these levels is announced in world chat, once per player and item,
        // with the gold they've spent upgrading it so far.
        'announce_at' => [10, 15],
    ],

    /*
    | Reforging (in the workshop): roll a random suffix onto a weapon, shield
    | or armour copy, e.g. "Iron Sword of the Bear". Reforging again replaces
    | it. A roll first picks the suffix's rarity by `odds` (%), then one suffix
    | of that rarity at random. Suffixes do not bind an item.
    |
    | Flat stats: each `stats` weight gives
    |   max(1, round(weight x item level x stat_power[suffix rarity]))
    | so a suffix keeps pace with the gear it sits on (gear gives about 1.2
    | attack, 0.9 defence or 3 HP per level at Common). Effects are flat and
    | added to the item's own before the per-item effect_caps.
    |
    | Cost: a fixed amount of gold by the rarity of the item being reforged.
    | Suffixes have a rarity of their own (shown on the item), but the suffix
    | is written in the item's colour.
    */
    'reforge' => [
        'slots' => [1, 2, 3], // Slot::Weapon, Shield, Armour
        'odds' => [1 => 50, 2 => 27, 3 => 14, 4 => 6.5, 5 => 2, 6 => 0.5],
        'stat_power' => [1 => 0.10, 2 => 0.15, 3 => 0.22, 4 => 0.30, 5 => 0.40, 6 => 0.55],
        'gold' => [1 => 1, 2 => 2, 3 => 4, 4 => 8, 5 => 15, 6 => 25],
        // Rolling a suffix of this rarity or higher is announced in world chat.
        'announce_from' => 5,
        'suffixes' => [
            // Common
            'bear' => ['name' => 'of the Bear', 'rarity' => 1, 'stats' => ['hp' => 3]],
            'boar' => ['name' => 'of the Boar', 'rarity' => 1, 'stats' => ['atk' => 1]],
            'tortoise' => ['name' => 'of the Tortoise', 'rarity' => 1, 'stats' => ['def' => 1]],
            'magpie' => ['name' => 'of the Magpie', 'rarity' => 1, 'effects' => ['silver_pct' => 2]],
            'owl' => ['name' => 'of the Owl', 'rarity' => 1, 'effects' => ['xp_pct' => 1]],
            'hare' => ['name' => 'of the Hare', 'rarity' => 1, 'effects' => ['dodge_pct' => 1]],
            // Uncommon
            'wolf' => ['name' => 'of the Wolf', 'rarity' => 2, 'stats' => ['atk' => 1], 'effects' => ['crit_pct' => 1]],
            'ox' => ['name' => 'of the Ox', 'rarity' => 2, 'stats' => ['def' => 0.7, 'hp' => 2]],
            'leech' => ['name' => 'of the Leech', 'rarity' => 2, 'stats' => ['hp' => 1], 'effects' => ['lifesteal_pct' => 1]],
            'hedgehog' => ['name' => 'of the Hedgehog', 'rarity' => 2, 'stats' => ['def' => 0.5], 'effects' => ['thorns_pct' => 3]],
            'fortune' => ['name' => 'of Fortune', 'rarity' => 2, 'effects' => ['loot_pct' => 3, 'silver_pct' => 2]],
            // Rare
            'falcon' => ['name' => 'of the Falcon', 'rarity' => 3, 'stats' => ['atk' => 0.8], 'effects' => ['crit_pct' => 2]],
            'bastion' => ['name' => 'of the Bastion', 'rarity' => 3, 'stats' => ['def' => 1, 'hp' => 2]],
            'mender' => ['name' => 'of the Mender', 'rarity' => 3, 'stats' => ['hp' => 2], 'effects' => ['hp_regen_pct' => 2]],
            'scholar' => ['name' => 'of the Scholar', 'rarity' => 3, 'effects' => ['xp_pct' => 3]],
            'brigand' => ['name' => 'of the Brigand', 'rarity' => 3, 'effects' => ['pillage_pct' => 4, 'silver_pct' => 3]],
            // Epic
            'lion' => ['name' => 'of the Lion', 'rarity' => 4, 'stats' => ['atk' => 1, 'def' => 0.5, 'hp' => 1.5]],
            'viper' => ['name' => 'of the Viper', 'rarity' => 4, 'effects' => ['crit_pct' => 3, 'dodge_pct' => 2]],
            'vampire' => ['name' => 'of the Vampire', 'rarity' => 4, 'stats' => ['atk' => 0.5], 'effects' => ['lifesteal_pct' => 3]],
            'sentinel' => ['name' => 'of the Sentinel', 'rarity' => 4, 'stats' => ['def' => 1], 'effects' => ['pvp_def_pct' => 5]],
            // Legendary
            'dragon' => ['name' => 'of the Dragon', 'rarity' => 5, 'stats' => ['atk' => 1, 'hp' => 2], 'effects' => ['crit_pct' => 3]],
            'phoenix' => ['name' => 'of the Phoenix', 'rarity' => 5, 'stats' => ['hp' => 3], 'effects' => ['hp_regen_pct' => 4, 'lifesteal_pct' => 2]],
            'titan' => ['name' => 'of the Titan', 'rarity' => 5, 'stats' => ['def' => 1.2, 'hp' => 2], 'effects' => ['thorns_pct' => 5]],
            'plenty' => ['name' => 'of Plenty', 'rarity' => 5, 'effects' => ['silver_pct' => 8, 'loot_pct' => 5, 'crate_pct' => 3]],
            // Mythic
            'void' => ['name' => 'of the Void', 'rarity' => 6, 'stats' => ['atk' => 1.2], 'effects' => ['crit_pct' => 5, 'lifesteal_pct' => 3]],
            'eternity' => ['name' => 'of Eternity', 'rarity' => 6, 'stats' => ['atk' => 0.8, 'def' => 0.8, 'hp' => 2.5], 'effects' => ['dodge_pct' => 3]],
            'storm' => ['name' => 'of the Storm', 'rarity' => 6, 'stats' => ['atk' => 1], 'effects' => ['crit_pct' => 4, 'dodge_pct' => 4]],
        ],
    ],

    // Parties: when one member wins a hunt, every other member gets a share of
    // the experience and silver it earned: offline members (nothing done in the
    // last online_minutes) get the bigger share; online members get less but
    // fight with boon_pct% of their party-mates' attack, defence and max health
    // added to their own (hunts and raids, not PvP).
    'party' => [
        'max_size' => 5,
        // When one of you wins a hunt: members who are playing get this share of its experience and silver, members who are away less.
        'share_online_pct' => 30,
        'share_offline_pct' => 10,
        'online_minutes' => 5,
        'boon_pct' => 10,
        'invite_hours' => 1,
    ],

    /* Guilds: their own chat, no attacking each other, a bank fed by a tax on
       members' looted silver (hunts, raids, PvP), shared storage, and wars.
       In a war, enemy members can be attacked across war.level_range levels;
       each PvP win between them scores, and when it ends (after war.hours, or
       a surrender) the winner takes war.spoils_pct% of the loser's bank. */
    'guild' => [
        'create_cost' => 5000,
        'max_members' => 30,
        'max_tax_pct' => 25,
        'invite_hours' => 24,
        'storage_slots' => 100,
        'log' => 50,
        'war' => ['hours' => 24, 'level_range' => 10, 'spoils_pct' => 10],
    ],

    /* Creatures very rarely carry gold: gold => chance (%) per won hunt,
       checked largest first (10 gold at 0.001%, else 1 gold at 0.01%). */
    'gold_drops' => [10 => 0.001, 1 => 0.01],

    /* Hunt loot. hunt_rarity_roll: chance (per mille) that the rarest creature
       allowed in a hunt is at least each rarity (checked rarest first; the rest
       are Common). loot_chance: chance (0..1) a won fight drops gear, by the
       creature's rarity (plus the loot_pct effect). drop_weights: relative odds
       of each rarity for a dropped item, never above the creature's own.
       crate_chance: chance (0..1) of a crate, by creature rarity (times 1 + crate_pct%).
       potion_drop_pct: chance (%) of a potion after a win. */
    'hunt_rarity_roll' => [6 => 5, 5 => 20, 4 => 60, 3 => 135, 2 => 260],
    'loot_chance' => [1 => 0.20, 2 => 0.28, 3 => 0.38, 4 => 0.55, 5 => 0.80, 6 => 1.0],
    'drop_weights' => [1 => 600, 2 => 260, 3 => 100, 4 => 32, 5 => 7, 6 => 1],
    'crate_chance' => [1 => 0.03, 2 => 0.04, 3 => 0.06, 4 => 0.10, 5 => 0.25, 6 => 0.6],
    'potion_drop_pct' => 12,

    /* Seeded item stats (applied by "Recalculate items" in the admin panel or a
       content reseed). item_rarity_mult scales gear and pet stats by rarity;
       gear_stat_per_level is attack, defence and HP per item level for each slot
       at Common; pet_stat_per_level the same for pets. */
    'item_rarity_mult' => [1 => 1.0, 2 => 1.25, 3 => 1.55, 4 => 1.95, 5 => 2.2, 6 => 2.6],
    'gear_stat_per_level' => [
        'weapon' => ['atk' => 1.2, 'def' => 0.2, 'hp' => 0.8],
        'shield' => ['atk' => 0.15, 'def' => 0.9, 'hp' => 1.5],
        'armour' => ['atk' => 0.2, 'def' => 0.8, 'hp' => 3.0],
    ],
    'pet_stat_per_level' => ['atk' => 0.5, 'def' => 0.5, 'hp' => 1.5],

    /* The lowest item level each rarity exists at: no Epics below level 30,
       Legendaries and Mythics only in the upper end game. Gear, pets and
       trinkets below these are seeded a rarity lower, and drops, crates,
       pet missions and world bosses never give a rarer item to a lower level. */
    'rarity_min_level' => [4 => 30, 5 => 65, 6 => 65],

    'regen' => [
        'hp_pct_per_minute' => 3,
        'energy_per_minute' => 3,
        'max_minutes' => 1440,
    ],

    // You can attack anyone within level_range levels of you. Someone attacked by a
    // player their level or higher gets counter_seconds to counterattack: the fight
    // is then theirs, with +counter_atk_pct% attack and no defending bonus for the
    // attacker. Otherwise it is settled as a normal attack when the time runs out.
    'pvp' => [
        'shield_seconds' => 3600,
        'pillage_pct' => 0.15,
        'min_hp_pct' => 20,
        'defender_def_bonus' => 1.2,
        // New players can't be attacked for this long. Attacking someone ends it early.
        'new_player_shield_hours' => 48,
        'level_range' => 5,
        'counter_seconds' => 10,
        'counter_atk_pct' => 10,
    ],

    'auction' => [
        'fee_pct' => 0.05,
        'durations' => [6, 12, 24, 48],
    ],

    'daily' => [
        'gold' => 10,
        'silver_per_level' => 40,
        'silver_base' => 60,
    ],

    /*
    | Hunt creature stats by level (raid bosses keep their own, steeper curve).
    | Creatures follow the gear you can wear: their level is pulled back toward
    | the last gear tier (tier_weight), so a creature just before a new tier is
    | sized for the gear you actually have.
    |   L' = L - tier_weight * (L - last gear tier at or below L)
    |   base m = rarity mult ^ (base_pow - 1): the flat parts grow faster with
    |   rarity, so rare creatures are a match for low-level gear too.
    |   hp = (hp_base * base m + hp_per_level*L' + hp_quad*L'^2) * rarity mult,
    |   atk = (atk_base * base m + atk_per_level*L') * (1 + (rarity mult - 1) * atk_rarity), def = def_per_level*L'.
    | Tuned so that only Epic +15 gear (or better) at the creature's own level
    | always beats a Mythic (from level 16 up): Epic +12 wins ~85-95%, Epic +10
    | ~25-65%, Rare +15 ~15-30%; a level under it ~95%, two under ~45-90%.
    | Commons cost plain gear ~25-60% health; a new character wins in its starter kit.
    */
    'enemy_curve' => ['hp_base' => 10, 'hp_per_level' => 11, 'hp_quad' => 0, 'atk_base' => 1, 'atk_per_level' => 2.25, 'atk_rarity' => 1, 'def_per_level' => 2, 'tier_weight' => 0.7, 'base_pow' => 2.25],
    /* Hunt creature stats by rarity (rewards and raid bosses use enemy_rarity_mult). */
    'hunt_rarity_mult' => [1 => 1.0, 2 => 1.4, 3 => 1.9, 4 => 2.6, 5 => 3.4, 6 => 4.3],
    /* Levels at which each gear tier starts (matches the gear tiers in ContentSeeder). */
    'gear_tier_levels' => [1, 5, 10, 15, 20, 27, 35, 44, 54, 65, 77, 90, 105],

    /*
    | Blows in hunts (raids use the older formula). Damage = (attack x a roll
    | in variance% + level_add x attacker level) x the level gap, then cut by
    | defence as a share:
    |   x K / (K + defence), K = armour_base + armour_per_level x attacker level
    | so defence always helps but never makes you untouchable. Each level the
    | attacker is above the defender adds level_gap_pct% (and each level
    | below takes it off), between gap_min_pct% and gap_max_pct%.
    */
    'hunt_combat' => [
        'variance' => [70, 130],
        'level_add' => 1,
        'armour_base' => 10,
        'armour_per_level' => 5,
        'level_gap_pct' => 5,
        'gap_min_pct' => 50,
        'gap_max_pct' => 150,
    ],

    /* Multiplier on an enemy's rewards (and raid bosses' hp and attack) by rarity. */
    'enemy_rarity_mult' => [1 => 1.0, 2 => 1.2, 3 => 1.4, 4 => 1.8, 5 => 2.6, 6 => 4.0],

    /* Gear effects (summed across equipped items) and their descriptions. */
    'effects' => [
        'silver_pct' => '+%d%% silver from hunts',
        'xp_pct' => '+%d%% experience',
        'loot_pct' => '+%d%% loot chance',
        'crit_pct' => '%d%% critical hit chance',
        'dodge_pct' => '%d%% chance to dodge',
        'lifesteal_pct' => 'Heal %d%% of damage dealt',
        'energy_regen' => '+%d energy every regen tick',
        'hp_regen_pct' => '+%d%% HP every regen tick',
        'pvp_def_pct' => '+%d%% defence when defending',
        'pillage_pct' => '+%d%% silver stolen in Blood Ranks',
        'hunt_energy' => '-%d energy per hunt',
        'crate_pct' => '+%d%% crate drop chance',
        'thorns_pct' => 'Reflect %d%% of damage taken (before defence)',
        // Only alchemy elixirs give these (see alchemy below): a share of your attack, defence or max HP.
        'atk_pct' => '+%d%% attack',
        'def_pct' => '+%d%% defence',
        'max_hp_pct' => '+%d%% max HP',
    ],

    /* Thorns from all your gear together reflect at most this share (%) of a blow. */
    'thorns_max_pct' => 40,

    /* The most any single item can give of these effects, upgrades included. */
    'effect_caps' => ['xp_pct' => 15, 'thorns_pct' => 25],

    /* Effects only consumables use: applied once when used, never summed as gear. */
    'consume_effects' => ['hp_pct', 'hp', 'energy', 'gold'],

    /* Sensei training: each step adds `step` to a stat from its `base`. Every
       gold_every-th training level (5, 10, 15...) costs its number in gold;
       the levels in between cost silver (Balance::trainCost). */
    'train' => [
        'atk' => ['label' => 'Attack', 'step' => 1, 'base' => 1],
        'def' => ['label' => 'Defence', 'step' => 1, 'base' => 1],
        'max_hp' => ['label' => 'Max HP', 'step' => 10, 'base' => 100],
        'max_energy' => ['label' => 'Max Energy', 'step' => 5, 'base' => 100],
    ],
    'train_gold_every' => 5,

    /* Gold every new character starts with. */
    'starter_gold' => 500,
    'starter_kit' => [
        'bronze_sword' => 1,
        'bronze_shield' => 1,
        'bronze_armour' => 1,
        'potion_hp' => 3,
        'key_cache' => 2,
        'crate_hunter' => 2,
    ],
    /* Starter items that are bound to the character: usable, but never sold on the auction house. */
    'starter_bound' => ['key_cache', 'crate_hunter'],

    /* Crates: guaranteed Legendary+ after this many openings without one. */
    'pity_threshold' => 40,
    /* Chance (%) that a pity prize is Mythic rather than Legendary. */
    'pity_mythic_pct' => 15,

    /* Odds (%) for Uncommon..Mythic per crate tier. */
    'crate_tiers' => [
        1 => ['key' => 'crate_hunter', 'odds' => [2 => 70.0, 3 => 22.0, 4 => 6.0, 5 => 1.6, 6 => 0.4]],
        2 => ['key' => 'crate_warlord', 'odds' => [2 => 60.0, 3 => 27.0, 4 => 9.0, 5 => 3.0, 6 => 1.0]],
        3 => ['key' => 'crate_void', 'odds' => [2 => 50.0, 3 => 30.0, 4 => 13.0, 5 => 5.0, 6 => 2.0]],
        4 => ['key' => 'crate_gilded', 'odds' => [2 => 40.0, 3 => 32.0, 4 => 18.0, 5 => 7.5, 6 => 2.5]],
    ],

    'salvage_dust' => [1 => 2, 2 => 5, 3 => 15, 4 => 50, 5 => 200, 6 => 600],
    'forge_cost' => [5 => 1200, 6 => 3500],

    /* Gold shop: item key => [bundle size => gold]. Energy potions are gold-only.
       Crates are never sold: they drop from hunting and raids. */
    'gold_prices' => [
        'key_cache' => [1 => 150, 5 => 650, 12 => 1400],
        'potion_energy' => [1 => 10, 5 => 45],
        'potion_energy_greater' => [1 => 25, 5 => 110],
    ],

    /* Silver merchant: item key => price each. */
    'merchant' => [
        'potion_hp' => 120,
        'potion_hp_greater' => 900,
    ],
    'merchant_max_qty' => 50,
    /* Health potions bought from the merchant share a daily count (resets at
       midnight UTC). Once you've bought more than a tier's threshold today,
       each further potion costs its price times that tier's multiplier. */
    'merchant_daily' => [
        'items' => ['potion_hp', 'potion_hp_greater'],
        'tiers' => [0 => 1, 20 => 10, 50 => 50],
    ],

    /*
    | What the merchant pays for your items, in silver. Deliberately well below
    | what other players pay on the auction house. Keys (bought with gold) and
    | bound starter items are not bought.
    |   gear, pets, trinkets: (base + per_level * level_req) * rarity multiplier
    */
    'merchant_buys' => [
        'base' => 16,
        'per_level' => 8,
        'rarity_mult' => [0 => 1, 1 => 1, 2 => 1.8, 3 => 3.5, 4 => 7, 5 => 16, 6 => 40],
        'crates' => [1 => 100, 2 => 300, 3 => 800, 4 => 2000],
        'consumables' => ['potion_hp' => 60, 'potion_hp_greater' => 450, 'potion_energy' => 25, 'potion_energy_greater' => 60],
        'consumable_default' => 10,
        // Herbs and reagents, and brewed elixirs, by rarity.
        'reagents' => [1 => 8, 2 => 20, 3 => 60, 4 => 200, 5 => 800],
        'elixirs' => [1 => 40, 2 => 90, 3 => 200, 4 => 500, 5 => 1500],
    ],

    /* Real-money gold packages (price in minor units). */
    'gold_packages' => [
        'pouch' => ['gold' => 500, 'price' => 499, 'label' => 'Pouch of Gold'],
        'chest' => ['gold' => 1200, 'price' => 999, 'label' => 'Chest of Gold', 'bonus' => '+20%'],
        'hoard' => ['gold' => 2800, 'price' => 1999, 'label' => "Dragon's Hoard", 'bonus' => '+40%'],
        'vault' => ['gold' => 7500, 'price' => 4999, 'label' => 'Royal Vault', 'bonus' => '+50%'],
    ],

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY', 'gbp'),
    ],

    /*
    | Raids. The world boss is always around (3-day window, respawns an hour
    | after it dies). Scheduled events run at wall-clock times in 'timezone'.
    |   raiders  typical active players it should take to kill
    |   strikes  strikes each of them is expected to land in the window
    |   level_up boss level above the active players' average
    |   rewards  multiplier on the silver/XP pot
    */
    /*
    | Raids. The world boss roams for everyone. Daily and weekly raids run per
    | tier: each tier's players see only their own tier's raid, a run of
    | bosses (tiers.bosses; the weekly adds weekly_extra) fought one at a time,
    | each tougher than the last. Raid bosses never appear as world bosses.
    |
    | Every boss that falls pays silver and experience by damage dealt to it.
    | Clearing the whole raid also pays crates and keys by rank, and everyone
    | who dealt at least epic_min_share_pct% of the raid's damage gets one of
    | the tier's raid Epics, with a legendary_per_mille in 1,000 chance at the
    | tier's raid Legendary. A weekly clear also guarantees one of the tier's
    | weekly-only Legendaries. Bots get the silver, experience and crates only.
    |
    | Health is sized so a typical raider needs about `strikes` strikes across
    | the whole raid, with `raiders` of them taking part.
    */
    'raids' => [
        'timezone' => 'Europe/London',
        /* World boss: one roams at a time, picked to suit a random active player.
           Players more than max_over levels above it can't strike it (it's
           for those it suits), unless they joined before outlevelling it.
           Its loot is gear near its own level: gear[rank] is the rarity for
           that damage rank (ranks past the last key get the last rarity),
           with gear_upgrade_pct a chance of one rarity better. */
        'world' => [
            'days' => 3, 'cooldown_minutes' => 60, 'max_over' => 15,
            'gear' => [1 => 4, 2 => 3, 3 => 3, 4 => 3, 11 => 2],
            'gear_upgrade_pct' => 20,
        ],
        'tiers' => [
            1 => ['min' => 1, 'max' => 20, 'bosses' => 3, 'name' => 'Barrowdeep'],
            2 => ['min' => 21, 'max' => 45, 'bosses' => 5, 'name' => 'The Drowned Keep'],
            3 => ['min' => 46, 'max' => 75, 'bosses' => 6, 'name' => 'The Glass Sepulchre'],
            4 => ['min' => 76, 'max' => 110, 'bosses' => 8, 'name' => 'Titanfall Spire'],
            5 => ['min' => 111, 'max' => 150, 'bosses' => 10, 'name' => 'Throne of the Fallen Star'],
        ],
        'weekly_extra' => 2,
        'epic_min_share_pct' => 1,
        /* Boss loot never guarantees better than Epic: each Epic prize has
           this chance (per mille) of being a Legendary instead. */
        'legendary_per_mille' => 5,
        'weekly_legendary_per_mille' => 20,
        'events' => [
            'daily' => [
                'label' => 'Daily raid', 'times' => ['12:00', '20:00'], 'days' => null,
                'minutes' => 90, 'raiders' => 7.5, 'strikes' => 10, 'rewards' => 1.5,
            ],
            'weekly' => [
                'label' => 'Weekly raid', 'times' => ['21:00'], 'days' => [6],
                'minutes' => 180, 'raiders' => 12, 'strikes' => 20, 'rewards' => 4,
            ],
        ],
    ],

    /* Crate pulls of this rarity or better (5 = Legendary) are announced in world chat. */
    'announce_crate_rarity' => 5,

    /* Gear players loot from creatures: this rarity or better (3 = Rare) joins
       the recent big pulls; this or better (4 = Epic) is announced in world chat. */
    'loot_log_rarity' => 3,
    'announce_drop_rarity' => 4,

    /* Gold <-> silver exchange between players (an order book). */
    'exchange' => [
        'fee_pct' => 0.02,           // taken from the silver the seller receives
        'max_open_orders' => 10,
        'max_price' => 1_000_000,    // silver per gold
        'max_quantity' => 100_000,   // gold per order
        'min_buy_pct' => 0.75,       // buy orders must be at least 75% of fair price (0 disables)
    ],

    'trades' => [
        'expires_hours' => 24,
        'max_lines' => 10,          // different items per side
        'max_pending_outgoing' => 20,
    ],

    'chat' => [
        'max_length' => 300,
        'history' => 60,
        'rate_max' => 5,
        'rate_window' => 10,
        'keep_days_world' => 7,
        'keep_days_whisper' => 30,
        // Mute lengths (minutes) admins can pick from chat.
        'mute_minutes' => [10, 60, 1440, 10080],
        // How long (minutes) clients are told about removed messages when polling.
        'removed_window' => 60,
    ],

    /*
    | Alchemy. Herbs and other reagents come home with pets from missions and
    | with you from expeditions; brew them into elixirs at the Alchemy bench
    | (instant, for the reagents plus a small silver fee). Drinking an elixir
    | gives its effects for its minutes: drinking the same one again restarts
    | the clock; at most max_active different elixirs work at once.
    |
    | Reagents: tier sets the levels that find them (1: everyone, 2: level 30+,
    | 3: level 65+). expedition_only ones never come from pets, and min_minutes
    | keeps the rarest for long expeditions. A find first rolls a rarity
    | (gather_weights; expeditions boost Rare and up), then a reagent of it.
    */
    'alchemy' => [
        'max_active' => 3,
        'tier_levels' => [1 => 1, 2 => 30, 3 => 65],
        'gather_weights' => [1 => 600, 2 => 280, 3 => 90, 4 => 25, 5 => 5],
        // Each mission roll (one per 3 hours, at least one): chance (%) the pet brings herbs, and how many.
        'pet_gather_pct' => 40,
        'pet_gather_qty' => [1, 3],
        'pet_max_rarity' => 3,
        'reagents' => [
            'silverleaf' => ['name' => 'Silverleaf', 'rarity' => 1, 'tier' => 1, 'description' => 'A pale herb that grows on every hillside. The base of most brews.'],
            'bloodmoss' => ['name' => 'Bloodmoss', 'rarity' => 1, 'tier' => 1, 'description' => 'Damp red moss scraped from old battlefields.'],
            'sunpetal' => ['name' => 'Sunpetal', 'rarity' => 2, 'tier' => 1, 'description' => 'Warm to the touch, even at night.'],
            'moonwater' => ['name' => 'Moonwater Dew', 'rarity' => 3, 'tier' => 1, 'expedition_only' => true, 'description' => 'Collected before dawn on long journeys.'],
            'emberroot' => ['name' => 'Emberroot', 'rarity' => 2, 'tier' => 2, 'description' => 'Smoulders faintly when cut.'],
            'frostcap' => ['name' => 'Frostcap', 'rarity' => 2, 'tier' => 2, 'description' => 'A mushroom that rimes your fingers with ice.'],
            'wyrm_lichen' => ['name' => 'Wyrmscale Lichen', 'rarity' => 3, 'tier' => 2, 'description' => 'Grows only where dragons have slept.'],
            'giants_marrow' => ['name' => "Giant's Marrow", 'rarity' => 4, 'tier' => 2, 'expedition_only' => true, 'description' => 'Scraped from bones as long as a cart.'],
            'duskbloom' => ['name' => 'Duskbloom', 'rarity' => 3, 'tier' => 3, 'description' => 'Opens only as the sun goes down.'],
            'starthistle' => ['name' => 'Starthistle', 'rarity' => 3, 'tier' => 3, 'description' => 'Its seeds glow like distant stars.'],
            'void_salt' => ['name' => 'Void Salt', 'rarity' => 4, 'tier' => 3, 'expedition_only' => true, 'description' => 'Black crystals from the edge of the world.'],
            'ghost_orchid' => ['name' => 'Ghost Orchid', 'rarity' => 5, 'tier' => 1, 'expedition_only' => true, 'min_minutes' => 480, 'description' => 'Found only by those who travel through the night.'],
            'phoenix_ash' => ['name' => 'Phoenix Ash', 'rarity' => 5, 'tier' => 1, 'expedition_only' => true, 'min_minutes' => 720, 'description' => 'Still warm. Only the longest journeys find it.'],
        ],
        /* Elixirs: item key => name, rarity, the level needed to brew it, its
           reagents (key => quantity), the silver fee, and what it does for how long. */
        'recipes' => [
            'elixir_might' => ['name' => 'Elixir of Might', 'rarity' => 1, 'level' => 1, 'silver' => 40, 'reagents' => ['silverleaf' => 3, 'bloodmoss' => 2], 'minutes' => 60, 'effects' => ['atk_pct' => 8]],
            'elixir_ironbark' => ['name' => 'Ironbark Tonic', 'rarity' => 1, 'level' => 1, 'silver' => 40, 'reagents' => ['silverleaf' => 3, 'sunpetal' => 1], 'minutes' => 60, 'effects' => ['def_pct' => 8]],
            'elixir_vigour' => ['name' => 'Draught of Vigour', 'rarity' => 1, 'level' => 1, 'silver' => 40, 'reagents' => ['bloodmoss' => 3, 'sunpetal' => 1], 'minutes' => 60, 'effects' => ['max_hp_pct' => 12]],
            'elixir_scholar' => ['name' => "Scholar's Brew", 'rarity' => 2, 'level' => 5, 'silver' => 80, 'reagents' => ['sunpetal' => 2, 'moonwater' => 1], 'minutes' => 60, 'effects' => ['xp_pct' => 10]],
            'elixir_prospector' => ['name' => "Prospector's Tincture", 'rarity' => 2, 'level' => 5, 'silver' => 80, 'reagents' => ['silverleaf' => 4, 'moonwater' => 1], 'minutes' => 60, 'effects' => ['silver_pct' => 15, 'loot_pct' => 8]],
            'elixir_might_greater' => ['name' => 'Greater Elixir of Might', 'rarity' => 3, 'level' => 30, 'silver' => 300, 'reagents' => ['emberroot' => 3, 'wyrm_lichen' => 1], 'minutes' => 60, 'effects' => ['atk_pct' => 15]],
            'elixir_ironbark_greater' => ['name' => 'Greater Ironbark Tonic', 'rarity' => 3, 'level' => 30, 'silver' => 300, 'reagents' => ['frostcap' => 3, 'wyrm_lichen' => 1], 'minutes' => 60, 'effects' => ['def_pct' => 15]],
            'elixir_quickstep' => ['name' => 'Quickstep Philtre', 'rarity' => 3, 'level' => 30, 'silver' => 300, 'reagents' => ['emberroot' => 2, 'frostcap' => 2], 'minutes' => 60, 'effects' => ['crit_pct' => 4, 'dodge_pct' => 4]],
            'elixir_troll' => ['name' => 'Troll Blood Draught', 'rarity' => 3, 'level' => 30, 'silver' => 300, 'reagents' => ['bloodmoss' => 4, 'wyrm_lichen' => 1], 'minutes' => 120, 'effects' => ['hp_regen_pct' => 4, 'lifesteal_pct' => 3]],
            'elixir_second_wind' => ['name' => 'Second Wind', 'rarity' => 4, 'level' => 30, 'silver' => 600, 'reagents' => ['frostcap' => 3, 'giants_marrow' => 1], 'minutes' => 120, 'effects' => ['energy_regen' => 1]],
            'elixir_warding' => ['name' => 'Warding Draught', 'rarity' => 4, 'level' => 65, 'silver' => 1200, 'reagents' => ['duskbloom' => 2, 'void_salt' => 1], 'minutes' => 180, 'effects' => ['pvp_def_pct' => 20, 'thorns_pct' => 10]],
            'elixir_starlight' => ['name' => 'Starlight Draught', 'rarity' => 4, 'level' => 65, 'silver' => 1200, 'reagents' => ['starthistle' => 3, 'void_salt' => 1], 'minutes' => 120, 'effects' => ['xp_pct' => 20, 'energy_regen' => 1]],
            'elixir_fortune' => ['name' => "Fortune's Favour", 'rarity' => 5, 'level' => 1, 'silver' => 500, 'reagents' => ['ghost_orchid' => 1, 'sunpetal' => 3, 'silverleaf' => 5], 'minutes' => 120, 'effects' => ['silver_pct' => 30, 'loot_pct' => 20, 'crate_pct' => 10, 'xp_pct' => 10]],
            'elixir_dragonheart' => ['name' => 'Dragonheart Elixir', 'rarity' => 5, 'level' => 30, 'silver' => 2000, 'reagents' => ['phoenix_ash' => 1, 'emberroot' => 3, 'wyrm_lichen' => 2], 'minutes' => 120, 'effects' => ['atk_pct' => 20, 'def_pct' => 10, 'max_hp_pct' => 15, 'crit_pct' => 5]],
        ],
    ],

    /*
    | Expeditions: you set off for one of the pet mission lengths and come back
    | with reagents, silver, experience and (on long ones) sometimes a crate.
    | While away you can't hunt, raid, attack, counter or train, and nobody can
    | attack you: only the economy (shops, auctions, exchange, trades, crates,
    | workshop, alchemy, pets) stays open. Cost: gold_per_hour gold an hour,
    | less discount_pct% for the long ones, paid in gold or in silver at the
    | exchange's current fair price. Coming home early forfeits the cost and
    | pays recall_pct% of the rewards earned so far.
    |   reagent finds = gathers_per_hour x hours (Rare and better reagents are
    |                   rare_boost_per_hour x hours more likely, so long trips find more of them)
    |   silver        = (silver_base + silver_per_level x level) x hours ^ silver_pow
    |   experience    = xp_pct_per_hour% of your current level's requirement per hour
    */
    'expeditions' => [
        'gold_per_hour' => 50,
        'discount_pct' => [480 => 10, 720 => 20, 1440 => 25],
        'gathers_per_hour' => 3,
        'rare_boost_per_hour' => 0.15,
        'silver_base' => 20,
        'silver_per_level' => 8,
        'silver_pow' => 0.9,
        'xp_pct_per_hour' => 1.5,
        // Chance (%) of a crate for your level, by length (minutes, the longest that fits).
        'crate_pct' => [480 => 20, 720 => 35, 1440 => 60],
        'recall_pct' => 50,
    ],

    /* Public URL of the web client (redirect target after Discord login, payment pages). */
    'client_url' => env('GAME_CLIENT_URL', env('APP_URL')),
];
