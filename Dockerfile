FROM php:8.5-fpm-bookworm

ENV DEBIAN_FRONTEND=noninteractive
WORKDIR /var/www/html

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates curl libpq-dev libzip-dev nginx supervisor unzip \
    && for attempt in 1 2 3 4 5; do \
        if pecl install redis; then redis_installed=1; break; fi; \
        echo "PECL Redis download failed (attempt ${attempt}/5); retrying..."; \
        sleep $((attempt * 5)); \
    done \
    && test "${redis_installed:-0}" = 1 \
    && docker-php-ext-enable redis \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --optimize-autoloader

COPY . .
RUN composer dump-autoload --no-dev --no-interaction --optimize \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && php artisan storage:link

COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/templates/default.conf.template
COPY docker/php/zz-app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/php/zz-pool.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint

RUN php-fpm -tt && chmod 0755 /usr/local/bin/entrypoint

EXPOSE 10000
USER www-data
ENTRYPOINT ["/usr/local/bin/entrypoint"]
