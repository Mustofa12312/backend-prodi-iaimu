# syntax=docker/dockerfile:1
FROM php:8.4-fpm-alpine AS base
RUN apk add --no-cache libpq libzip libpng libjpeg-turbo freetype icu-libs postgresql-client \
 && apk add --no-cache --virtual .build $PHPIZE_DEPS postgresql-dev libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev icu-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql gd zip bcmath pcntl intl \
 && pecl install redis && docker-php-ext-enable redis \
 && apk del .build
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-iums.ini
WORKDIR /app

FROM base AS dev

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM base AS production
COPY --from=vendor /app /app
RUN php artisan package:discover --ansi && chown -R www-data:www-data storage bootstrap/cache
USER www-data
