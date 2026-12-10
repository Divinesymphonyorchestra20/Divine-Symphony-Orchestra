# Laravel API: PHP 8.2 FPM with only the extensions it needs.
FROM composer:2 AS vendor
WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY backend/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

FROM php:8.2-fpm-bookworm
RUN docker-php-ext-install pdo_mysql opcache \
 && { echo "opcache.enable=1"; echo "opcache.validate_timestamps=0"; echo "expose_php=0"; \
      echo "upload_max_filesize=13M"; echo "post_max_size=14M"; echo "memory_limit=256M"; } > /usr/local/etc/php/conf.d/dso.ini \
 && { echo "[www]"; echo "clear_env = no"; echo "pm.max_children = 10"; } > /usr/local/etc/php-fpm.d/zz-dso.conf
WORKDIR /var/www/backend
COPY --from=vendor --chown=www-data:www-data /app ./
RUN rm -f .env && mkdir -p storage/app/private storage/framework/cache storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache
COPY deploy/api-entrypoint.sh /usr/local/bin/dso-entrypoint
RUN chmod +x /usr/local/bin/dso-entrypoint
USER www-data
ENTRYPOINT ["dso-entrypoint"]
CMD ["php-fpm"]
