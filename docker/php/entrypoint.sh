#!/bin/sh
set -e

# storage/app is a named Docker volume (decision 17). It starts empty, so make sure
# Laravel's local and public disk roots exist before anything runs.
mkdir -p /var/www/html/storage/app/private /var/www/html/storage/app/public

if [ ! -w /var/www/html/storage/app/private ] || [ ! -w /var/www/html/storage/app/public ]; then
    echo "app-entrypoint: /var/www/html/storage/app is not writable by $(id -un) ($(id -u):$(id -g))" >&2
    echo "app-entrypoint: the 'media' volume keeps the owner of the image that first created it;" >&2
    echo "app-entrypoint: build with the same HOST_UID/HOST_GID as before, or recreate the volume." >&2
    exit 1
fi

# Same behaviour as the official docker-php-entrypoint: flags go to php-fpm.
if [ "${1#-}" != "$1" ]; then
    set -- php-fpm "$@"
fi

exec "$@"
