FROM billing_base
USER root
WORKDIR /opt/tpe-runtime
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress --no-dev --no-plugins --no-scripts --optimize-autoloader \
    && rm -rf /tmp/composer \
    && php -r 'exit(extension_loaded("pcntl") && extension_loaded("posix") ? 0 : 1);'
COPY worker.php health.php start.sh ./
WORKDIR /srv/warehouse
USER www-data
