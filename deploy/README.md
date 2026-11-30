# Deploying tradeGame to a Raspberry Pi

Tested layout: Raspberry Pi OS (Debian 12 "bookworm", 64-bit), nginx, PHP 8.2
FPM, MariaDB. Any Debian/Ubuntu box works the same way.

## 1. Packages

```bash
sudo apt update
sudo apt install -y git nginx mariadb-server php8.2-fpm php8.2-mysql php8.2-curl php8.2-mbstring php8.2-xml
```

## 2. Database

```bash
sudo mysql -e "CREATE DATABASE tradeGame CHARACTER SET utf8mb4;
CREATE USER 'tradegame'@'localhost' IDENTIFIED BY 'choose-a-password';
GRANT ALL ON tradeGame.* TO 'tradegame'@'localhost'; FLUSH PRIVILEGES;"
```

## 3. Code

```bash
sudo mkdir -p /var/www && cd /var/www
sudo git clone https://github.com/ADReece/tradegame.git tradeGame
sudo chown -R www-data:www-data tradeGame
cd tradeGame
sudo -u www-data cp includes/config-example.php includes/config.php
sudo -u www-data nano includes/config.php      # env=production, app_url, DB password, Stripe keys
sudo -u www-data php migrations/migrate.php
sudo -u www-data php bin/seed-bots.php 20 1 30  # optional
```

`migrate.php` builds the whole schema on an empty database, so a fresh install
needs nothing else. To start from the original 2019 game data instead, import
the dump *before* the first migration run (it drops and recreates the legacy
tables, so never import it into a database that has already been migrated):

```bash
mysql -u tradegame -p tradeGame < tradeGame.sql
sudo -u www-data php migrations/migrate.php
```

## 4. nginx

`/etc/nginx/sites-available/tradegame`:

```nginx
server {
    listen 80;
    server_name _;
    root /var/www/tradeGame;
    index index.php;

    # Hide code and docs but still serve includes/style.css, app.js and imgs/.
    location ~ ^/(includes|migrations|bin|docs|deploy)/.*\.(php|md|sh|sql)$ { return 404; }
    location = /tradeGame.sql { return 404; }
    location ~ /\. { deny all; }

    location / { try_files $uri $uri/ =404; }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/tradegame /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

If you prefer Apache, the repository's `.htaccess` already blocks the internal
directories; enable `mod_rewrite` and `AllowOverride All`.

## 5. Cron

```bash
sudo -u www-data crontab -e
```

```
* * * * *  php /var/www/tradeGame/includes/cron_jobs/cron_minute.php >/dev/null 2>&1
0 * * * *  php /var/www/tradeGame/includes/cron_jobs/cron_hour.php   >/dev/null 2>&1
```

## 6. Each release

```bash
cd /var/www/tradeGame && sudo -u www-data bin/deploy.sh main
```

`bin/deploy.sh` fetches the branch, hard-resets to it, runs migrations and
reloads PHP-FPM. Pass a branch name to deploy something other than the current
one.

The reload needs root, and the script runs as `www-data`. Allow `www-data` to
run exactly that one command without a password (adjust the PHP version to
match `ls /run/php/`):

```bash
echo 'www-data ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.2-fpm.service' \
  | sudo tee /etc/sudoers.d/tradegame-fpm-reload >/dev/null
sudo chmod 440 /etc/sudoers.d/tradegame-fpm-reload
sudo visudo -cf /etc/sudoers.d/tradegame-fpm-reload
```

Without the rule the deploy still completes, but it prints a warning and you
need to run `sudo systemctl reload php8.2-fpm` yourself.

## HTTPS

If the Pi is reachable from the internet, put it behind a Cloudflare Tunnel or
use `certbot --nginx`. Stripe webhooks need HTTPS.
