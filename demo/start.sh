#!/bin/sh
set -eu
umask 077
test "$APP_ENV" = local && test "$DB_HOST" = sandbox && test "$DB_DATABASE" = fixtures || exit 1
case "${TPE_DEMO:-0}" in
    0) ;;
    1) test -f /opt/tpe-runtime/worker.php ;;
    *) exit 1 ;;
esac
APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
export APP_KEY
php artisan migrate --force --no-interaction
# Only the HTML controller is published. Concurrent Laravel requests stay inside this container.
# Separate sockets keep both charges from queueing behind one PHP worker.
if [ "${TPE_DEMO:-0}" = 1 ]; then
    # Every private TPE session is cloned from this template.
    php -r '
        require "docker/verify-layout.php";
        verifyLeanLayout(new PDO("pgsql:host=sandbox;dbname=fixtures", "presenter", getenv("DB_PASSWORD")));
    '
    # Each permanent listener loads Laravel once. Avoid a separate shared
    # opcode cache per process. Short-lived load workers keep their settings.
    for port in 8081 8082; do
        APP_RUNNING_IN_CONSOLE=false TPE_DEMO_PORT="$port" php -d display_errors=0 \
            -d opcache.enable_cli=0 /opt/tpe-runtime/worker.php start &
    done
else
    # Build once with this container's fresh key. Only the private playground
    # listeners read it. The controller and weekly jobs own their configuration.
    export DEMO_HTTP_CONFIG=/srv/warehouse/storage/framework/demo-http.php
    rm -f "$DEMO_HTTP_CONFIG"
    APP_CONFIG_CACHE="$DEMO_HTTP_CONFIG" php artisan config:cache
    for port in 8081 8082; do
        APP_CONFIG_CACHE="$DEMO_HTTP_CONFIG" php -d display_errors=0 -S "127.0.0.1:$port" demo/api.php &
    done
fi
exec php -d display_errors=0 -S 0.0.0.0:8090 demo/router.php
