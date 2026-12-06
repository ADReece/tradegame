#!/bin/sh
# Redeploys the tradegame Coolify service when ghcr.io/adreece/tradegame:latest
# changes (the Images workflow moves :latest after every push to main).
# Runs every minute from /etc/cron.d/tradegame-autodeploy on the production server.
# /etc/tradegame-autodeploy.env (root, 600) sets COOLIFY_TOKEN (a Coolify API
# token with the "deploy" ability) and SERVICE_UUID.
set -eu
. /etc/tradegame-autodeploy.env
WEB=ghcr.io/adreece/tradegame:latest
BOT=ghcr.io/adreece/tradegame-bot:latest
STATE=/var/lib/tradegame-autodeploy
log() { logger -t tradegame-autodeploy "$*"; echo "$*"; }

mkdir -p "$STATE"
exec 9>"$STATE/lock"
flock -n 9 || exit 0

docker pull -q "$BOT" >/dev/null
docker pull -q "$WEB" >/dev/null
latest=$(docker image inspect -f '{{.Id}}' "$WEB")
running=$(docker inspect -f '{{.Image}}' "web-$SERVICE_UUID" 2>/dev/null || echo none)
triggered=$(cat "$STATE/triggered" 2>/dev/null || true)

# Already running, or already asked Coolify for this image (don't retry a failed deploy every minute).
[ "$latest" = "$running" ] && exit 0
[ "$latest" = "$triggered" ] && exit 0

echo "$latest" > "$STATE/triggered"
log "new image $latest (running $running): deploying"
# Coolify pulls the images and recreates the containers; the web container migrates on start.
if ! resp=$(curl -fsS -X POST -H "Authorization: Bearer $COOLIFY_TOKEN" \
  "http://127.0.0.1:8000/api/v1/deploy?uuid=$SERVICE_UUID" 2>&1); then
  rm -f "$STATE/triggered"   # retry next minute
  log "deploy request failed: $resp"
  exit 1
fi
log "$resp"
