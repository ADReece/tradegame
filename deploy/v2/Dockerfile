# tradeGame v2: Laravel API (Octane on FrankenPHP) + built Vue client in one image.
# Build from the repository root:  docker build -f deploy/v2/Dockerfile -t tradegame:v2 .
# The same image runs the web server, the scheduler, the queue worker and Reverb
# (see docker-compose.yml); only the command differs.

FROM node:22-alpine AS web
WORKDIR /web
COPY web/package*.json ./
RUN npm ci
COPY web/ ./
# Websockets go through the same host (Caddy proxies /app to Reverb), so the
# client only needs the public key, which is safe to embed.
ARG VITE_REVERB_APP_KEY=""
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_HOST="" VITE_REVERB_PORT="" VITE_REVERB_SCHEME=""
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY server/composer.json server/composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

FROM serversideup/php:8.3-frankenphp
USER root
COPY deploy/v2/docker/tradegame.caddyfile /etc/frankenphp/caddyfile-server.d/tradegame.caddyfile
COPY --chown=www-data:www-data server/ /var/www/html
COPY --chown=www-data:www-data --from=vendor /app/vendor /var/www/html/vendor
# The SPA lives alongside Laravel's public files; Caddy serves app.html for client routes.
COPY --chown=www-data:www-data --from=web /web/dist/ /var/www/html/public/
RUN cd /var/www/html && mv public/index.html public/app.html \
 && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/ \
 && rm -rf tests .env database/database.sqlite \
 && php artisan package:discover --ansi \
 && chown -R www-data:www-data storage bootstrap/cache public/frankenphp-worker.php
ENV PHP_OPCACHE_ENABLE=1 \
    PHP_DATE_TIMEZONE=UTC \
    AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=true \
    TRUSTED_PROXY=local \
    HEALTHCHECK_PATH=/up \
    SHOW_WELCOME_MESSAGE=false \
    OCTANE_WORKERS=4 \
    OCTANE_MAX_REQUESTS=1000
USER www-data
# Long-lived Laravel workers: the app boots once per worker, not per request.
# The scheduler, queue and Reverb services override this command.
CMD ["sh", "-c", "exec php artisan octane:start --server=frankenphp --host=0.0.0.0 --port=8080 --admin-port=2019 --caddyfile=/etc/frankenphp/Caddyfile --workers=\"$OCTANE_WORKERS\" --max-requests=\"$OCTANE_MAX_REQUESTS\""]
