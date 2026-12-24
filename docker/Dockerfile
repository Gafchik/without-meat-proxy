# Images are named by their content, so nobody can swap them. Dependabot brings the updates

# The panel is the same for every processor, so it is built natively even when the image is for another one
FROM --platform=$BUILDPLATFORM node:24-alpine@sha256:deb5d6677935319519001805859a80efb24b45a7e9e291f574809f3b938eba6f AS panel
WORKDIR /app
COPY package.json package-lock.json vite.config.js ./
RUN npm ci --no-audit --no-fund --ignore-scripts
COPY resources resources
RUN npm run build

FROM dunglas/frankenphp:1-php8.5@sha256:b4d48156eddb8f24b56b27f19d046745d2b27c7a576f2d762c31d02937361e93

RUN install-php-extensions pdo_pgsql pcntl opcache zip intl
# For the daily copy of the database, see backup.sh. The version has to be the one of the server.
# tesseract reads pictures, so that a key on a screenshot is noticed too, see Sight.php
RUN apt-get update && apt-get install -y --no-install-recommends age postgresql-client-17 tesseract-ocr tesseract-ocr-rus && rm -rf /var/lib/apt/lists/*
# The right to open ports below 1024 is not needed, and a container without privileges could not start with it
RUN setcap -r /usr/local/bin/frankenphp
COPY docker/php.ini /usr/local/etc/php/conf.d/nomeat.ini
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
COPY --from=panel /app/public/build public/build
RUN composer dump-autoload --optimize --no-dev --no-scripts

# The code belongs to root, so whoever breaks into the app cannot change it
RUN mkdir -p storage/app/private /data/caddy /config/caddy \
    && chown -R www-data:www-data storage bootstrap/cache /data /config

ENV SERVER_NAME=:8090
USER www-data
