#!/bin/sh
set -eu
umask 077
if [ "${TPE_PROTECTED:-0}" = "1" ] && [ "${#TPE_BEARER}" -lt 32 ]; then
    echo "The resident API requires a private token with at least 32 characters." >&2
    exit 1
fi
php artisan config:cache
export APP_RUNNING_IN_CONSOLE=false
exec php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 /opt/tpe-runtime/worker.php start
