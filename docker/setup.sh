#!/bin/sh
set -eu
umask 077
if [ ! -s "$APP_KEY_FILE" ]; then
    php -r 'file_put_contents(getenv("APP_KEY_FILE").".tmp", "base64:".base64_encode(random_bytes(32)), LOCK_EX);'
    mv "$APP_KEY_FILE.tmp" "$APP_KEY_FILE"
fi
php artisan migrate --force --no-interaction
php artisan db:seed --force --no-interaction
# One damaged record must not keep every other client offline.
php artisan billing:reconcile || echo 'WARNING: starting with inconsistent records, listed above.' >&2
