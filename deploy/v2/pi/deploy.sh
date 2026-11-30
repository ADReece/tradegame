#!/usr/bin/env bash
# Update tradeGame v2 on the Pi:  sudo -u www-data /var/www/tradegame-v2/deploy/v2/pi/deploy.sh [branch]
set -euo pipefail
cd "$(dirname "$0")/../../.."
BRANCH="${1:-$(git rev-parse --abbrev-ref HEAD)}"
git fetch origin "$BRANCH" && git checkout -q "$BRANCH" && git reset -q --hard "origin/$BRANCH"

( cd server && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
  && php artisan migrate --force && php artisan optimize )
( cd web && npm ci --silent && npm run build --silent && cp -r dist/assets ../server/public/ && cp dist/index.html ../server/public/app.html )
if [ -f discord-bot/.env ]; then ( cd discord-bot && npm ci --silent && npm run build --silent ); fi

# Restart the long-running processes so they load the new code (see the sudoers rule in README.md).
for s in php8.3-fpm tradegame-reverb tradegame-queue tradegame-bot; do
  sudo -n systemctl reload-or-restart "$s.service" 2>/dev/null || echo "!! could not restart $s (sudoers rule missing?)"
done
echo "==> Deployed $(git rev-parse --short HEAD)"
