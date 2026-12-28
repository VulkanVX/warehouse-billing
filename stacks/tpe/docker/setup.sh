#!/bin/sh
set -eu
umask 077
if [ ! -s "$APP_KEY_FILE" ]; then
    php -r 'file_put_contents(getenv("APP_KEY_FILE").".tmp", "base64:".base64_encode(random_bytes(32)), LOCK_EX);'
    mv "$APP_KEY_FILE.tmp" "$APP_KEY_FILE"
fi
php artisan migrate --force --no-interaction
# Check the fresh project layout before writing any sample data.
php docker/verify-layout.php
php artisan db:seed --force --no-interaction
# Preserve warnings for unrelated ledger errors. A missing read index or
# untracked arrival would give the API or scheduler an incomplete view.
php docker/verify-layout.php --reconcile
