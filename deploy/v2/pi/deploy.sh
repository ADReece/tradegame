#!/usr/bin/env bash
# Update tradeGame v2 on the Pi:  sudo -u www-data /var/www/tradegame-v2/deploy/v2/pi/deploy.sh [branch]
set -euo pipefail
cd "$(dirname "$0")/../../.."
BRANCH="${1:-$(git rev-parse --abbrev-ref HEAD)}"

# www-data has no writable home: give Composer and npm a scratch one.
SCRATCH=$(mktemp -d)
trap 'rm -rf "$SCRATCH"' EXIT
export HOME="$SCRATCH" COMPOSER_HOME="$SCRATCH/composer" npm_config_cache="$SCRATCH/npm"

echo "==> Fetching $BRANCH"
git fetch -q origin "$BRANCH" && git checkout -q "$BRANCH" && git reset -q --hard "origin/$BRANCH"

echo "==> API"
( cd server && composer install -q --no-dev --no-interaction --prefer-dist --optimize-autoloader \
  && php artisan migrate --force && php artisan optimize >/dev/null )

echo "==> Web client"
# The client needs the public Reverb key; websockets use the page's own host and port.
VITE_REVERB_APP_KEY=$(sed -n 's/^REVERB_APP_KEY=//p' server/.env)
export VITE_REVERB_APP_KEY VITE_REVERB_HOST= VITE_REVERB_PORT= VITE_REVERB_SCHEME=
( cd web && npm ci --silent --no-audit --no-fund && npx vite build >/dev/null \
  && rm -rf ../server/public/assets && cp -r dist/assets ../server/public/ && cp dist/index.html ../server/public/app.html )

if [ -f discord-bot/.env ]; then
  echo "==> Discord bot"
  ( cd discord-bot && npm ci --silent --no-audit --no-fund && npm run -s build )
fi

# Restart long-running processes so they load the new code (sudoers rule in deploy/v2/README.md).
for s in php8.3-fpm tradegame-reverb tradegame-queue tradegame-bot; do
  systemctl list-unit-files "$s.service" >/dev/null 2>&1 || continue
  sudo -n systemctl reload-or-restart "$s.service" 2>/dev/null && echo "==> Restarted $s" || echo "!! could not restart $s"
done
echo "==> Deployed $(git rev-parse --short HEAD)"
