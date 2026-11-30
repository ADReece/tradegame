#!/bin/sh
# Points nginx's /app/ websocket proxy at Reverb. Runs at container start (serversideup entrypoint.d).
host="${REVERB_PROXY_HOST:-reverb}"
case "$host" in *[!A-Za-z0-9._-]*) echo "REVERB_PROXY_HOST has invalid characters" >&2; exit 1;; esac
sed -i "s/__REVERB_PROXY_HOST__/$host/" /etc/nginx/server-opts.d/zz-tradegame.conf
