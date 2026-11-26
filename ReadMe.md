# tradeGame

A quick-session browser RPG: hunt creatures for silver, gear and experience,
train with the Sensei, open crates for pets and trinkets, raid world bosses and
pillage other players in the Blood Ranks.

Version 0.3 is the modernised rewrite. See `docs/AUDIT.md` for what the game
is, what was wrong with the 2019 code, and the decisions behind this version.

## Requirements

- PHP 8.1 or newer with `mysqli`, `curl`, `json`, `mbstring`
- MySQL 8 or MariaDB 10.5+
- Any web server that runs PHP (Apache with `.htaccess`, nginx, or `php -S` for development)

No Composer packages, no build step.

## Setup

```bash
cp includes/config-example.php includes/config.php   # fill in DB (and optionally Stripe) details
mysql -u root -p -e "CREATE DATABASE tradeGame CHARACTER SET utf8mb4"
mysql -u root -p tradeGame < tradeGame.sql            # original data; skip for an empty game
php migrations/migrate.php                            # schema changes + all content
php bin/seed-bots.php 20 1 30                         # optional: wandering bot players
```

Run locally with `php -S 127.0.0.1:8080` and open http://127.0.0.1:8080/.

### Cron

Health and energy regenerate lazily when a player loads a page, so the game
works without cron. Add these for auctions to settle, bots to roam and world
bosses to spawn while nobody is online:

```
* * * * *  php /var/www/tradeGame/includes/cron_jobs/cron_minute.php >/dev/null 2>&1
0 * * * *  php /var/www/tradeGame/includes/cron_jobs/cron_hour.php   >/dev/null 2>&1
```

### Payments

Gold is sold through Stripe Checkout. Put a secret key and a webhook signing
secret in `includes/config.php`, point a Stripe webhook at
`/payments/webhook.php` with the `checkout.session.completed` event, and the
Buy gold tab goes live. Without keys the tab explains that payments are off.
`php bin/grant-gold.php <player> <amount>` credits gold by hand.

## Layout

| Path | Purpose |
| --- | --- |
| `*.php` (root) | Pages. Each one requires `includes/bootstrap.php` first. |
| `includes/bootstrap.php` | Config, DB, session, CSRF, flash messages, game log |
| `includes/balance.php` | Every curve and table: XP, enemy stats, loot odds, crate odds, prices |
| `includes/functions.php` | Players, items, enemies, hunting, PvP, auctions, training, raids |
| `includes/inventory_functions.php` | Equip, consume, compare |
| `includes/gacha.php` | Crates, keys, pity, salvage, forge, gold shop, Stripe |
| `includes/ui.php`, `includes/layout/` | HTML helpers and the page shell |
| `includes/style.css`, `includes/app.js` | Theme and the small front-end (tooltips, nav, crate reel) |
| `migrations/` | Schema and content migrations, applied by `migrate.php` |
| `bin/` | CLI tools: seed bots, grant gold, deploy |
| `deploy/` | Raspberry Pi / Linux server deployment notes |

## Deploying

`deploy/README.md` covers a Raspberry Pi running Raspberry Pi OS (Debian) with
nginx and PHP-FPM. Once set up, each release is:

```bash
sudo -u www-data bin/deploy.sh
```

which pulls the branch, runs migrations and reloads PHP-FPM.
