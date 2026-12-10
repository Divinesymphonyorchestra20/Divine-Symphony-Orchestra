#!/bin/sh
# Prepares Laravel's caches from the container environment, then runs the given command.
set -e
mkdir -p storage/app/private storage/framework/cache storage/framework/views storage/logs
php artisan config:cache >/dev/null
php artisan route:cache >/dev/null
exec "$@"
