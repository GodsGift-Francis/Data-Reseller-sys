FROM php:8.3-fpm-alpine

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
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 9000
CMD ["php-fpm"]
