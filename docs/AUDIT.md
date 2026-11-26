# tradeGame codebase audit (November 2026)

## What the game is

tradeGame (v0.1.2, 2018–2019) is a text-based browser RPG in the Torn / Mafia Wars /
Kingdom of Loathing tradition: short sessions, an energy budget that refills over
time, and persistent progression. The loop is:

1. **Hunt** – spend energy to find a creature near your level, then fight it in
   automatic rounds. Win for silver, experience and a chance at loot.
2. **Equip** – gear found in hunts goes into five slots (weapon, shield, armour,
   pet, effect) and adds attack, defence and hit points.
3. **Train** – pay silver to the Sensei to raise attack, defence, max HP and
   max energy, capped by your level.
4. **Blood Ranks (PvP)** – attack other players within three levels for 30
   energy. The winner steals 30% of the loser's silver and gains rating; the
   loser gets an hour-long shield.
5. **Auction House** – list items for silver with a bid and a buyout, 5% fee.
6. **Raids** – a shared world boss (Malevolent Spirit, level 20) that everyone
   chips damage off, tracked in a JSON file.

Players have `silver` (earned in play) and `gold` (a premium currency that was
never wired to anything), which is the natural hook for monetisation.

## Shape of the code (before this change)

| Area | Files | Notes |
| --- | --- | --- |
| Pages | 22 top-level `.php` files | each includes `header.php`, which opens the DB and the session |
| Logic | `includes/functions.php` (866 lines), `inventory_functions.php` | all mysqli with string interpolation |
| Cron | `includes/cron_jobs/*` | regen every minute, bot attacks every hour, hard-coded server paths |
| Data | `tradeGame.sql` | 9 tables, 36 items, 24 enemies, 50 players (levels 1–30) |
| UI | `style.css`, inline HTML | black background, Courier, fixed right nav, hover-only tooltips |

## Problems found

Security
- Every query interpolates user input (`$_GET['pid']`, auction ids, item ids,
  bids). SQL injection on almost every page.
- Passwords are unsalted MD5. All 50 seeded accounts share one hash.
- No output escaping; player names render as raw HTML.
- CSRF tokens exist (`serious_tokens.php`) but most forms skip the check, and
  `hunt.php` has the check commented out.
- `error_reporting(0)` hides every failure. Several `header('Location')`
  calls run after output has started and silently do nothing.
- `whos_online.php` iterates the PHP session directory and dumps every
  session's contents. `createquip.php` creates bot accounts on any GET.
  `test.php` is a drop-table viewer linked from the live navigation.

Correctness
- `rand(1, 1.2)` is always 1, so the "random" combat variance never happens.
- Training max HP / max energy compares the string `'maxhp'` minus 100. On
  PHP 8 that is a `TypeError`; on PHP 5 it silently meant 0.
- `select_enemy` has overlapping dice ranges (rare is unreachable, mythic and
  legendary overlap).
- `giveItem()` in the raid has its arguments the wrong way round.
- `hunt.php` says a search costs 5 energy but charges 2, and the "tired"
  threshold is 7.
- The XP curve `exp(level*0.4)*1.3` is exponential: level 30 needs 210 000 XP,
  level 50 would need 485 million. The game cannot be played past the low 30s.
- Enemy XP uses the same exponential and the fight formula lets defence add
  to your own damage, so higher levels are unwinnable without legendary gear.
- Auction end times add "now" to the end timestamp, so every listing shows
  decades remaining.
- `trainStat` uses `switch` with boolean cases, which always matches the
  first case.
- Raid damage is stored in a flat JSON file with no locking.

Platform
- PHP short tags and the `x-httpd-php56` handler. PHP 5.6 has been end of life
  since 2018.
- No dependency management, no tests, no migrations: schema changes mean
  editing the dump by hand.

## Decisions made in the modernisation

- **Stay a plain PHP app.** A Laravel rewrite was mooted in the README, but
  the game is 2 500 lines and runs on shared hosting. A small bootstrap with
  prepared statements, a layout, and a migration runner gets 90% of the value
  with none of the deployment change. PHP 8.1+ is the target.
- **Keep the data model**, extend it. Existing players, inventories and
  auctions survive. Migrations add the trinket slot, item effects, crates,
  keys, gold orders, raid tables and re-curve every player's XP requirement.
- **Rebalance with formulas, not tables.** Enemies, gear and XP are generated
  from level-based curves (`includes/balance.php`) so the game plays to level
  120 and beyond. The existing hand-made content stays in the pool.
- **Effects engine.** Pets and trinkets carry a JSON `effects` column
  (`silver_pct`, `xp_pct`, `loot_pct`, `crit_pct`, `dodge_pct`,
  `energy_regen`, `pvp_def_pct`, `pillage_pct`, `lifesteal_pct`,
  `hunt_energy`), aggregated once per request and applied in combat, loot and
  regen. This is what makes legendary pulls feel different rather than
  "+30 Atk".
- **Monetisation follows the CS:GO case model with modern consumer
  protections**: crates drop from play, keys cost gold, odds are shown on the
  page, there is a pity counter (guaranteed Legendary+ by 40 opens),
  duplicates salvage into dust, and the forge lets you buy a specific item
  with dust. Gold is sold through Stripe Checkout (no SDK needed) and a small
  daily login bonus keeps free players in the loop.
- **Delete the footguns**: `whos_online.php`, `test.php`, `itemlist.php` and
  `createquip.php` are gone. Bot seeding is a CLI script.
