FROM dunglas/frankenphp:1-php8.5

RUN install-php-extensions pdo_pgsql pcntl opcache zip intl
COPY docker/php.ini /usr/local/etc/php/conf.d/nomeat.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

ENV SERVER_NAME=:8090
