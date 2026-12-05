# T01 — Docker stack + Laravel 13 skeleton + base packages

Phase 1, task 1 of the MVP. Read `.kiro/steering/project.md`, `CLAUDE.md` and `docs/decisions.md` (decisions 14–32) first.
**Out of scope:** any domain table, model, Filament resource or importer (channels, voices, scripts…). Those are T02+.

## 1. Docker Compose (repository root)

Create `compose.yaml` with top-level `name: video-pipeline` (all containers prefixed by it; do **not** set `container_name`).
A MySQL 8.0 container from another project already listens on host port 3306 — do not touch it, do not reuse it.

| Service | Image / build | Host port | Notes |
|---|---|---|---|
| `app` | `docker/php/Dockerfile` (base `php:8.5-fpm`) | none | PHP-FPM; code bind-mounted at `/var/www/html` |
| `nginx` | `nginx:stable-alpine` + `docker/nginx/default.conf` | **8090** → 80 | serves `public/`, FastCGI to `app:9000` |
| `horizon` | same image as `app` | none | `php artisan horizon`; restart unless-stopped |
| `scheduler` | same image as `app` | none | `php artisan schedule:work` |
| `mysql` | `mysql:9.7` | **3307** → 3306 | named volume `mysql-data`; healthcheck; init script creates `video_pipeline` and `video_pipeline_testing` and grants both to the app user |
| `redis` | `redis:8-alpine` | none | named volume `redis-data`, AOF on |

Dockerfile requirements:
- Extensions: `pdo_mysql`, `redis` (PECL), `intl`, `zip`, `bcmath`, `pcntl`, `opcache`, `exif`, `gd` (Filament needs intl + zip; Horizon needs pcntl).
- Composer 2 copied from `composer:2`. No Node in this image (not needed yet).
- Runs as a non-root user whose UID/GID come from build args (default 1000) so files created in the bind mount are editable on the host.
- `docker/php/php.ini` with sane dev values (memory_limit 512M, upload_max_filesize/post_max_size 64M for JSON uploads, opcache on with revalidation for dev).

Media storage (decision 17): mount a named volume `media` at `/var/www/html/storage/app` in `app`, `horizon` and `scheduler`.
An entrypoint (or equivalent) must ensure `storage/app/private` and `storage/app/public` exist and are writable, since the volume starts empty.

`depends_on` with `condition: service_healthy` for mysql and redis. One command brings everything up: `docker compose up -d --build`.

## 2. Laravel 13 at the repository root

- Install `laravel/laravel` (Laravel ^13.23, required by Pest 5) **into the repository root**, preserving `CLAUDE.md`, `docs/`, `.kiro/`
  and merging the existing `.gitignore` (keep `.DS_Store`, `.env`, `.env.*`, `!.env.example`). Suggested way: `docker compose run --rm app composer create-project …` into a temp dir inside the container, then copy into place.
- `.env.example` (and a local `.env` generated from it, with `APP_KEY`):
  `APP_NAME="Video Pipeline"`, `APP_URL=http://localhost:8090`, `APP_LOCALE=pt_BR`, `APP_FALLBACK_LOCALE=en`,
  `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_DATABASE=video_pipeline`, user/password placeholders matching compose,
  `REDIS_HOST=redis`, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`.
- Application and database stay in **UTC**. Display timezone `America/Sao_Paulo` is applied in the Filament panel (decision 30).
- pt_BR translations for validation/auth messages (use Laravel's `lang:publish` plus pt_BR files; no new composer package unless strictly needed — if needed, list it in the report and do not install).

## 3. Users with UUID v7

- Change the default `users` migration to `$table->uuid('id')->primary()`; `sessions.user_id` → `foreignUuid()->nullable()->index()`.
- `User` model uses `HasUuids`. Test that a created user's id is a lowercase UUID **v7**.
- Jobs/cache/failed_jobs tables as Laravel ships them.

## 4. Packages (only these)

| Package | Use |
|---|---|
| `laravel/horizon` | queues; dashboard at `/horizon`, only for an authenticated user (gate) |
| `filament/filament` ^5 | panel at `/admin`, Filament login, `->timezone`/display in `America/Sao_Paulo` if supported, brand name "Video Pipeline", pt_BR |
| `pestphp/pest` ^5 + `pestphp/pest-plugin-laravel` ^5 (dev) | replace PHPUnit example tests with Pest |
| `laravel/pint` (dev) | already in skeleton; add `pint.json` with preset `laravel` + `declare_strict_types` |
| `larastan/larastan` ^3 (dev) | `phpstan.neon`, **level 6**, paths `app/`, `database/`, `routes/`, `config/` as reasonable |
| `laravel/boost` ^2 (dev) | install; if `boost:install` asks to write agent guideline files, allow only files outside `CLAUDE.md`, `docs/` and `.kiro/` (e.g. `AGENTS.md` is fine). Report what it created. |

Single user (decision): document `docker compose exec app php artisan make:filament-user` in the README. No public registration.

## 5. Tests and quality

- `phpunit.xml` uses MySQL `video_pipeline_testing` (host `mysql`), not SQLite.
- Pest tests (at least):
  - `GET /admin/login` returns 200; `/admin` redirects guests to login.
  - `/horizon` is not accessible to guests (403 or redirect).
  - User id is UUID v7 (`/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/`).
  - Tests run against `video_pipeline_testing` (assert the connection's database name).
- `README.md`: how to start (`docker compose up -d --build`), ports (8090 app, 3307 MySQL), create the admin user, run tests/pint/larastan.

## Acceptance criteria (verify each and paste the real output in the report)

1. `docker compose up -d --build` from a clean state → all six services up; `mysql` and `redis` healthy.
2. `docker compose exec app php artisan migrate --force` succeeds on `video_pipeline`.
3. `docker compose exec app ./vendor/bin/pest` → all green.
4. `docker compose exec app ./vendor/bin/pint --test` → clean.
5. `docker compose exec app ./vendor/bin/phpstan analyse` → no errors at level 6.
6. `curl -s -o /dev/null -w '%{http_code}' http://localhost:8090/admin/login` → `200`.
7. `docker compose exec horizon php artisan horizon:status` → running.
8. `docker compose ps` shows nothing bound to host port 3306 by this project.
