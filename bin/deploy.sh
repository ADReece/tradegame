#!/usr/bin/env bash
# Pull the latest code and apply migrations. Run from the repo root on the server.
#   bin/deploy.sh [branch]
set -euo pipefail
cd "$(dirname "$0")/.."
BRANCH="${1:-$(git rev-parse --abbrev-ref HEAD)}"

echo "==> Fetching $BRANCH"
git fetch origin "$BRANCH"
git checkout -q "$BRANCH"
git reset -q --hard "origin/$BRANCH"

if [ ! -f includes/config.php ]; then
  echo "!! includes/config.php is missing. Copy includes/config-example.php and fill it in." >&2
  exit 1
fi

echo "==> Running migrations"
php migrations/migrate.php

if command -v systemctl >/dev/null 2>&1; then
  FPM=$(systemctl list-units --type=service --no-legend 'php*-fpm*' 2>/dev/null | awk '{print $1}' | head -n1 || true)
  if [ -n "${FPM:-}" ]; then
    echo "==> Reloading $FPM"
    sudo systemctl reload "$FPM" || true
  fi
fi
echo "==> Deployed $(git rev-parse --short HEAD) on $BRANCH"
