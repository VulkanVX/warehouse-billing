FROM composer:2 AS composer
FROM debian:trixie-slim AS runtime
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        ca-certificates tzdata unzip php8.4-cli php8.4-opcache php8.4-bcmath php8.4-curl php8.4-mbstring \
        php8.4-pgsql php8.4-xml php8.4-zip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /srv/warehouse
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
COPY composer.json composer.lock ./
# Keep PHPUnit and Collision installed so the reviewer can run tests inside the app.
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader \
    && rm -rf /tmp/composer
COPY . .
RUN mkdir -p storage/framework/cache/data storage/framework/views storage/framework/sessions \
        storage/logs bootstrap/cache /var/lib/billing \
    && touch /var/lib/billing/app.key \
    && chown -R www-data:www-data storage bootstrap/cache /var/lib/billing \
    && composer dump-autoload --optimize --no-scripts --no-interaction \
    && composer check-platform-reqs \
    && chmod +x artisan
USER www-data
EXPOSE 8000
CMD ["sh", "docker/serve.sh"]

# The live workload uses the benchmark's psql fixtures and assertions verbatim.
FROM runtime AS playground
USER root
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends postgresql-client \
    && rm -rf /var/lib/apt/lists/*
USER www-data

# The normal build stays on the original runtime without the demo-only client.
FROM runtime AS service
