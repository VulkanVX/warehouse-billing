#!/bin/sh
set -eu
umask 077
APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
export APP_KEY
php artisan migrate --force --no-interaction
# Only the HTML controller is published. Concurrent Laravel requests stay inside this container.
# Separate sockets keep both charges from queueing behind one PHP worker.
php -d display_errors=0 -S 127.0.0.1:8081 demo/api.php &
php -d display_errors=0 -S 127.0.0.1:8082 demo/api.php &
exec php -d display_errors=0 -S 0.0.0.0:8090 demo/router.php
