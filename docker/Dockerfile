# The panel is the same for every processor, so it is built natively even when the image is for another one
FROM --platform=$BUILDPLATFORM node:24-alpine AS panel
WORKDIR /app
COPY package.json package-lock.json vite.config.js ./
RUN npm ci --no-audit --no-fund
COPY resources resources
RUN npm run build

FROM dunglas/frankenphp:1-php8.5

RUN install-php-extensions pdo_pgsql pcntl opcache zip intl
COPY docker/php.ini /usr/local/etc/php/conf.d/nomeat.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
COPY --from=panel /app/public/build public/build
RUN composer dump-autoload --optimize --no-dev --no-scripts

ENV SERVER_NAME=:8090
