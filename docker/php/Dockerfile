# syntax=docker/dockerfile:1
#
# Three stages:
#   assets  Node builds the Vite bundle (the portal 500s without the manifest)
#   app     php-fpm with vendor, built assets and Filament assets baked in
#   web     nginx serving the exact public/ from the app stage, so a host
#           checkout can never shadow the built assets with an empty public/
#
# Build context is the GENERATED app (bootstrap.sh output), which is the only
# place composer.json/package.json exist. See DEPLOY.md.

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
# Vite/Tailwind scan the Blade views for classes, so resources/ is the input.
COPY resources ./resources
COPY vite.config.js ./
RUN npm run build

FROM php:8.3-fpm-alpine AS app

RUN apk add --no-cache \
        git curl zip unzip icu-dev libzip-dev postgresql-dev \
        oniguruma-dev imagemagick imagemagick-dev libpng-dev \
        supervisor $PHPIZE_DEPS \
    && docker-php-ext-install pdo pdo_pgsql pgsql zip intl bcmath opcache pcntl exif \
    && pecl install imagick redis \
    && docker-php-ext-enable imagick redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-datari.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# .dockerignore keeps .env, vendor, node_modules, public/build and runtime
# state out of this copy; secrets arrive via env_file at runtime only.
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && php artisan filament:assets \
    && mkdir -p storage/app/public storage/framework/cache storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && ln -sfn ../storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache public \
    && chmod +x deploy.sh docker/scripts/backup.sh docker/scripts/restore-drill.sh

EXPOSE 9000
CMD ["php-fpm"]

FROM nginx:1.27-alpine AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
