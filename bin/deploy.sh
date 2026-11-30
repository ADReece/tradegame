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

# Reloading PHP-FPM clears OPcache. This script normally runs as www-data, which
# needs a sudoers rule for exactly this command (see deploy/README.md, section 6).
# sudo -n never prompts: without the rule it fails fast and we say so.
if command -v systemctl >/dev/null 2>&1; then
  FPM=$(systemctl list-units --type=service --no-legend 'php*-fpm*' 2>/dev/null | awk '{print $1}' | head -n1 || true)
  if [ -n "${FPM:-}" ]; then
    echo "==> Reloading $FPM"
    if [ "$(id -u)" -eq 0 ]; then
      systemctl reload "$FPM"
    elif ! sudo -n systemctl reload "$FPM" 2>/dev/null; then
      echo "!! Could not reload $FPM: $(id -un) may not run 'systemctl reload $FPM' without a password." >&2
      echo "!! Add the sudoers rule from deploy/README.md section 6, or reload it yourself." >&2
    fi
  fi
fi
echo "==> Deployed $(git rev-parse --short HEAD) on $BRANCH"
