# tradeGame v2: Laravel API + built Vue client in one nginx/PHP-FPM image.
# Build from the repository root:  docker build -f deploy/v2/Dockerfile -t tradegame:v2 .
# The same image runs the web server, the scheduler, the queue worker and Reverb
# (see docker-compose.yml); only the command differs.

FROM node:22-alpine AS web
WORKDIR /web
COPY web/package*.json ./
RUN npm ci
COPY web/ ./
# Websockets go through the same host (nginx proxies /app to Reverb), so the
# client only needs the public key, which is safe to embed.
ARG VITE_REVERB_APP_KEY=""
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_HOST="" VITE_REVERB_PORT="" VITE_REVERB_SCHEME=""
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY server/composer.json server/composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

FROM serversideup/php:8.3-fpm-nginx-alpine
USER root
RUN install-php-extensions pcntl
COPY --chown=www-data:www-data deploy/v2/docker/nginx.conf /etc/nginx/server-opts.d/zz-tradegame.conf
COPY --chmod=755 deploy/v2/docker/50-reverb-proxy-host.sh /etc/entrypoint.d/50-reverb-proxy-host.sh
COPY --chown=www-data:www-data server/ /var/www/html
COPY --chown=www-data:www-data --from=vendor /app/vendor /var/www/html/vendor
# The SPA lives alongside Laravel's public files; nginx serves app.html for client routes.
COPY --chown=www-data:www-data --from=web /web/dist/ /var/www/html/public/
RUN cd /var/www/html && mv public/index.html public/app.html \
 && rm -rf tests .env database/database.sqlite \
 && php artisan package:discover --ansi \
 && chown -R www-data:www-data storage bootstrap/cache
ENV NGINX_WEBROOT=/var/www/html/public \
    PHP_OPCACHE_ENABLE=1 \
    PHP_DATE_TIMEZONE=UTC \
    AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=true \
    TRUSTED_PROXY=local \
    SHOW_WELCOME_MESSAGE=false
USER www-data
