#!/bin/sh
set -e

# Written right before php-fpm starts; read by app-healthcheck. Lives in the container's
# own filesystem (never in the bind mount), so worktrees and the host never see it.
BOOTSTRAP_MARKER=/tmp/app-bootstrapped
MIGRATE_ATTEMPTS=10

log() {
    echo "app-entrypoint: $*"
}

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

# Bootstrap only for the `app` service (command php-fpm). horizon, scheduler and one-off
# `docker compose run app <command>` containers (used by agents in worktrees) skip it.
if [ "$1" = "php-fpm" ]; then
    rm -f "$BOOTSTRAP_MARKER"
    log "bootstrap: start"

    if [ ! -f vendor/autoload.php ]; then
        log "bootstrap: vendor/autoload.php missing, running composer install"
        composer install --no-interaction --prefer-dist
    else
        log "bootstrap: dependencies already installed"
    fi

    if [ ! -f .env ]; then
        echo "app-entrypoint: bootstrap: .env not found; run 'cp .env.example .env' and set the passwords" >&2
        exit 1
    fi

    app_key=$(sed -n 's/^APP_KEY=//p' .env | tail -n 1 | tr -d "\"' \r")
    if [ -z "$app_key" ]; then
        log "bootstrap: APP_KEY is empty, generating it"
        php artisan key:generate --force --no-interaction
    else
        log "bootstrap: APP_KEY already set"
    fi

    log "bootstrap: running migrations"
    attempt=1
    until php artisan migrate --force --no-interaction; do
        if [ "$attempt" -ge "$MIGRATE_ATTEMPTS" ]; then
            echo "app-entrypoint: bootstrap: migrations failed after $attempt attempts" >&2
            exit 1
        fi
        log "bootstrap: migrations failed (attempt $attempt/$MIGRATE_ATTEMPTS), retrying in 3s"
        attempt=$((attempt + 1))
        sleep 3
    done

    # Idempotent: global templates and reference prices everywhere; demo channel only in local.
    log "bootstrap: seeding"
    php artisan db:seed --force --no-interaction

    touch "$BOOTSTRAP_MARKER"
    log "bootstrap: done, starting php-fpm"
fi

exec "$@"
