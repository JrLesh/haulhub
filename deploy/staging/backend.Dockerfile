FROM composer:2 AS composer_binary
FROM php:8.5-fpm-bookworm
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer_binary /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/haulhub
COPY backend/composer.json backend/composer.lock backend/artisan ./
COPY backend/app ./app
COPY backend/bootstrap/app.php backend/bootstrap/providers.php ./bootstrap/
COPY backend/config ./config
COPY backend/database/migrations ./database/migrations
COPY backend/database/factories ./database/factories
COPY backend/database/seeders ./database/seeders
COPY backend/routes ./routes
COPY backend/public/index.php ./public/index.php
COPY deploy/staging/php.ini /usr/local/etc/php/conf.d/haulhub.ini
RUN mkdir -p bootstrap/cache storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --optimize-autoloader \
    && composer check-platform-reqs --no-dev \
    && chown -R www-data:www-data bootstrap/cache storage
USER www-data
CMD ["php-fpm", "-F"]
