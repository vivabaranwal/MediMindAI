# syntax=docker/dockerfile:1
# MediMind Laravel API: one container on a Render free web service (512 MB RAM).
# supervisord runs nginx (on $PORT), php-fpm, the queue worker and the scheduler, all as www-data.

# ---------------------------------------------------------------- dependencies
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

# --------------------------------------------------------------------- runtime
FROM php:8.3-fpm-alpine

RUN apk add --no-cache nginx supervisor icu-libs libzip libpq tzdata \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev postgresql-dev linux-headers \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip opcache pcntl \
    && apk del .build-deps \
    && rm -rf /tmp/* /var/cache/apk/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-medimind.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-medimind.conf
COPY docker/nginx.conf.template /etc/medimind/nginx.conf.template
COPY docker/supervisord.conf /etc/medimind/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/medimind-entrypoint

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html

# Writable: Laravel's storage and bootstrap cache, plus /tmp for nginx/fpm/supervisord runtime files.
# Everything else stays read-only to the app user.
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x /usr/local/bin/medimind-entrypoint \
    && rm -f /usr/local/etc/php-fpm.d/www.conf.default /usr/local/etc/php-fpm.d/zz-docker.conf \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data bootstrap/cache storage

USER www-data

ENV PORT=8000 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=info

EXPOSE 8000

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=5 \
    CMD wget -q -O /dev/null "http://127.0.0.1:${PORT}/up" || exit 1

ENTRYPOINT ["/usr/local/bin/medimind-entrypoint"]
