# SPDX-License-Identifier: AGPL-3.0-or-later
# Disposable Nginx + PHP-FPM integration target; neither is a TowerDNS runtime requirement.
FROM node:22-trixie-slim AS frontend
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts
COPY themes ./themes
COPY src ./src
COPY httpdocs ./httpdocs
COPY install ./install
COPY scripts ./scripts
COPY vite.config.ts svelte.config.js tsconfig.json ./
RUN npm run build

FROM docker.io/library/composer:2 AS composer-bin
FROM php:8.4-fpm-trixie
COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx openssl libicu-dev libonig-dev libpq-dev libsqlite3-dev unzip \
    && docker-php-ext-install intl mbstring pdo_mysql pdo_pgsql pdo_sqlite \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts
COPY . /var/www/html/
COPY --from=frontend /build/httpdocs/assets /var/www/html/httpdocs/assets
COPY --from=frontend /build/build/asset-manifest.json /var/www/html/build/asset-manifest.json
COPY --from=frontend /build/build/asset-release.json /var/www/html/build/asset-release.json
COPY docker/towerdns-nginx.conf /etc/nginx/nginx.conf
COPY docker/towerdns-nginx-fpm /usr/local/bin/towerdns-nginx-fpm
RUN chmod 755 /usr/local/bin/towerdns-nginx-fpm \
    && mkdir -p configs data logs cache/ratelimit install \
    && chown -R www-data:www-data configs data logs cache install \
    && chmod 755 httpdocs \
    && openssl req -x509 -nodes -newkey rsa:2048 -days 2 -subj '/CN=localhost' \
       -addext 'subjectAltName=DNS:localhost,IP:127.0.0.1' -keyout /etc/nginx/test.key -out /etc/nginx/test.crt \
    && chmod 600 /etc/nginx/test.key \
    && php scripts/activate-frontend.php \
    && php-fpm -t \
    && nginx -t
EXPOSE 8080
ENTRYPOINT ["towerdns-nginx-fpm"]
