# Deploying tradeGame v2

v2 is three programs in one repository:

| Folder | What | Runs as |
|---|---|---|
| `server/` | Laravel 13 API (`/api/v1`, public docs at `/docs/api` and OpenAPI spec at `/docs/api.json`), scheduler, queue worker, Reverb websockets | PHP 8.3+ |
| `web/` | Vue client, built to static files served next to the API on the same domain | built with Node 22 |
| `discord-bot/` | Discord bot that plays through the API | Node 20+ |

The web client and the API **must share a domain**: the client uses Laravel
Sanctum cookie auth, and websockets go through the same host at `/app`.

v2 starts with an empty database (no v1 data is carried over). Its migrations
create the schema **and load the game content**, so a fresh database is
playable immediately. Bots: `php artisan game:seed-bots 20 1 30`.

## Environment

Required in `server/.env` (or the container environment):

| Variable | Notes |
|---|---|
| `APP_KEY` | `php artisan key:generate --show` |
| `APP_URL`, `GAME_CLIENT_URL` | `https://<game host>` |
| `SANCTUM_STATEFUL_DOMAINS` | `<game host>` (add `:port` if not 80/443) |
| `DB_*` | MariaDB 10.6+/MySQL 8. The user needs CREATE/ALTER for migrations. |
| `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID/KEY/SECRET`, `REVERB_HOST/PORT/SCHEME` | Where the API reaches Reverb (internal) |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` | Where Reverb listens (Pi: `127.0.0.1`, `8097`; must match the `/app/` proxy: nginx on the Pi, Caddy in the image) |
| `QUEUE_CONNECTION` | Broadcasts are queued; run a worker. Docker: `redis` (with `REDIS_QUEUE_BLOCK_FOR=5`); Pi: `database` |
| `SESSION_SECURE_COOKIE=true` | When served over HTTPS |
| `DISCORD_CLIENT_ID/SECRET`, `DISCORD_REDIRECT_URI` | "Log in with Discord" (optional) |
| `STRIPE_SECRET_KEY/WEBHOOK_SECRET` | Card payments for gold (optional). Webhook: `POST /api/v1/webhooks/stripe` |

The web build needs `VITE_REVERB_APP_KEY` (the public Reverb key) at build time.
Leave `VITE_REVERB_HOST/PORT/SCHEME` empty to use the page's own host.

## Coolify (Docker)

Every push to `main` runs the **Images** workflow (`.github/workflows/images.yml`),
which builds both images and pushes them to GHCR as `v2-<short sha>` and `latest`:
`ghcr.io/adreece/tradegame` and `ghcr.io/adreece/tradegame-bot`. It needs the
repository variable `VITE_REVERB_APP_KEY` (the public Reverb key). Pull requests
only build them.

Production picks up a new `latest` by itself: `deploy/v2/autodeploy/tradegame-autodeploy.sh`
runs every minute from cron on the server, pulls `latest`, and when the web image
differs from the running one it calls Coolify's deploy API (`POST /api/v1/deploy?uuid=<service>`
on `127.0.0.1:8000`). Coolify pulls the images and recreates the containers; the
web container runs the migrations on start and the bot re-registers its slash commands.
Watch it with `journalctl -t tradegame-autodeploy`. To roll back, pin the images in
Coolify's compose to an older `v2-<sha>` tag and restart.

Server setup, once (as root):

```bash
install -m 755 deploy/v2/autodeploy/tradegame-autodeploy.sh /usr/local/bin/tradegame-autodeploy
install -m 644 deploy/v2/autodeploy/tradegame-autodeploy.cron /etc/cron.d/tradegame-autodeploy
# A Coolify API token with the "deploy" ability, and the Coolify service UUID:
printf "COOLIFY_TOKEN='%s'\nSERVICE_UUID=%s\n" '<token>' '<uuid>' > /etc/tradegame-autodeploy.env
chmod 600 /etc/tradegame-autodeploy.env
```

To build the images by hand instead:

```bash
docker build -f deploy/v2/Dockerfile --build-arg VITE_REVERB_APP_KEY=<key> -t tradegame:v2 .
docker build -t tradegame-bot:v2 discord-bot
```

> **Shared Docker networks (Coolify):** short names like `web` and `reverb` can resolve to *another* app's containers on Coolify's shared network. Set `REVERB_INTERNAL_HOST`, `REDIS_INTERNAL_HOST` and `TRADEGAME_INTERNAL_API_URL` to the unique container names (e.g. `reverb-<uuid>`, `redis-<uuid>`, `http://web-<uuid>:8080`).

> **Redis:** sessions, cache, rate limits and the queue use the bundled `redis` service. Set `REDIS_PASSWORD` to a long random string. It keeps nothing on disk, so restarting it signs browser users out once.

`deploy/v2/docker-compose.yml` runs the same image four ways: **web**
(Laravel Octane on FrankenPHP, runs migrations on start), **scheduler**, **queue** and
**reverb**, plus an optional **bot** (`--profile discord`). Point Coolify's
domain at `web:8080`. Caddy in the image routes `/api`, `/auth`, `/docs`,
`/up` to Laravel, `/app/*` to Reverb, and everything else to the Vue app.
Octane keeps `OCTANE_WORKERS` (default 4) Laravel workers booted and recycles
each after `OCTANE_MAX_REQUESTS` (default 1000) requests.

## Raspberry Pi (nginx + PHP-FPM + systemd)

One-off setup:

```bash
sudo apt install -y composer nodejs npm php8.3-{fpm,mysql,curl,mbstring,xml,intl,bcmath,sqlite3}
sudo git clone https://github.com/ADReece/tradegame.git -b v2 /var/www/tradegame-v2
sudo chown -R www-data:www-data /var/www/tradegame-v2
sudo -u www-data cp /var/www/tradegame-v2/server/.env.example /var/www/tradegame-v2/server/.env   # fill it in
sudo -u www-data php /var/www/tradegame-v2/server/artisan key:generate
sudo cp deploy/v2/pi/nginx-tradegame-v2.conf /etc/nginx/sites-available/   # set server_name + certificates
sudo cp deploy/v2/pi/tradegame-{reverb,queue,bot}.service /etc/systemd/system/
sudo systemctl enable --now tradegame-reverb tradegame-queue      # and tradegame-bot once configured
echo '* * * * * cd /var/www/tradegame-v2/server && php artisan schedule:run >/dev/null 2>&1' | sudo crontab -u www-data -
```

Allow the deploy script to restart the services, and nothing else:

```bash
echo 'www-data ALL=(root) NOPASSWD: /usr/bin/systemctl reload-or-restart php8.3-fpm.service, /usr/bin/systemctl reload-or-restart tradegame-reverb.service, /usr/bin/systemctl reload-or-restart tradegame-queue.service, /usr/bin/systemctl reload-or-restart tradegame-bot.service' | sudo tee /etc/sudoers.d/tradegame-v2
sudo chmod 440 /etc/sudoers.d/tradegame-v2 && sudo visudo -cf /etc/sudoers.d/tradegame-v2
```

Each release: `sudo -u www-data /var/www/tradegame-v2/deploy/v2/pi/deploy.sh v2`

## Cutting over from v1

v1 keeps running from the repository root until you switch. Do **not** merge
`v2` into `main` and redeploy v1 from it: v1's web root is the repository
root, so `server/`, `web/` and `discord-bot/` would become web-reachable.
Instead deploy v2 to its own directory or container (as above), point the
domain at it, then retire v1.
