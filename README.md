# Video Pipeline

Turns an approved script (JSON) into YouTube videos (long-form and Shorts) for several channels.
Product context, rules and phases: [`CLAUDE.md`](CLAUDE.md). Decisions: [`docs/decisions.md`](docs/decisions.md).

Stack: Laravel 13 · PHP 8.5 · MySQL 9.7 · Redis · Horizon · Filament 5 · Pest 5, all in Docker Compose.

## Requirements

- Docker with Compose v2. Nothing else on the host: PHP, Composer and the database run in containers.

## Start

On a fresh clone:

```sh
cp .env.example .env          # then set DB_PASSWORD and DB_ROOT_PASSWORD (compose refuses to start without them)
# Optional, before the first build: HOST_UID / HOST_GID in .env set the container user.
# The `media` volume keeps the owner it was created with, so do not change them afterwards.
docker compose up -d --build
docker compose exec app php artisan make:filament-user   # once, see "Admin user"
```

On every start the `app` container bootstraps itself before PHP-FPM starts
(`docker/php/entrypoint.sh`, logged as `app-entrypoint: bootstrap: …` in `docker compose logs app`):
`composer install` when `vendor/` is missing, `key:generate` when `APP_KEY` is empty, then `migrate --force`.
`app` becomes healthy only after that, and `horizon` and `scheduler` wait for it. The first start of a
fresh clone takes a few minutes (Composer). `horizon`, `scheduler` and one-off `docker compose run app …`
containers skip the bootstrap.

On its first start, the `mysql` container creates `video_pipeline` and `video_pipeline_testing`
(`docker/mysql/init/01-databases.sh`). The init script only runs on an empty `mysql-data` volume.

## Services and ports

| Service | Port on the host | Notes |
|---|---|---|
| `nginx` | **8090** → app at http://localhost:8090 | panel at `/admin`, queues at `/horizon` |
| `mysql` | **3307** (MySQL 9.7) | 3306 belongs to another project on this machine: do not use it |
| `redis` | none | queues, cache and sessions |
| `app` | none | PHP-FPM 8.5 |
| `horizon` | none | queue worker (`php artisan horizon`) |
| `scheduler` | none | `php artisan schedule:work` |

All containers are prefixed with `video-pipeline-`. Media files live in the named volume `media`,
mounted at `storage/app` (bind mounts on macOS are slow for video).

## Admin user

There is a single user and no public registration. Create it once:

```sh
docker compose exec app php artisan make:filament-user
```

Then sign in at http://localhost:8090/admin. Horizon (`/horizon`) is available to the same signed-in user.
The panel is in Portuguese and shows dates in `America/Sao_Paulo`; the app and the database use UTC.

## Tests and quality

Tests use MySQL, database `video_pipeline_testing` (see `phpunit.xml`). A guard in `tests/TestCase.php`
stops `RefreshDatabase` unless the database name ends in `_testing` or `_testing_<suffix>` (worktrees use
e.g. `-e DB_DATABASE=video_pipeline_testing_t02`), and refuses to run with a cached config
(`php artisan config:clear` first).

```sh
docker compose exec app ./vendor/bin/pest                # tests
docker compose exec app ./vendor/bin/pint --test         # code style (drop --test to fix)
docker compose exec app ./vendor/bin/phpstan analyse     # Larastan, level 6
```
