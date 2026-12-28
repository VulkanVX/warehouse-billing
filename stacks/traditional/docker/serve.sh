#!/bin/sh
set -eu

# Scope the snapshot to this server. Separate Artisan and test processes
# must still resolve their own environment (especially warehouse_test).
export APP_CONFIG_CACHE=/srv/warehouse/storage/framework/http-config.php
(
    umask 077
    rm -f "$APP_CONFIG_CACHE"
    php artisan config:cache
)
exec php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -S 0.0.0.0:8000 -t public public/index.php
