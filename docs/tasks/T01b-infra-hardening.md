# T01b — Infra hardening after the T01 review

Phase 1. Depends on T01. **Runs on the main checkout (agent `laravel-dev`) while T02 runs in a worktree.**
Because another agent is using the shared MySQL and Redis at the same time:
- never stop, restart or recreate `mysql` or `redis` (`docker compose up -d --build app horizon scheduler nginx` only, naming the services);
- never touch databases other than `video_pipeline` and `video_pipeline_testing`.

## 1. Bootstrap on start (review M3, decision 31)

Goal: on a fresh clone, after `cp .env.example .env` and filling the DB passwords, `docker compose up -d --build` leaves a working app.
(Compose itself refuses to start without `DB_PASSWORD`/`DB_ROOT_PASSWORD` in `.env` — that is intentional, keep it.)

In `docker/php/entrypoint.sh`, **only when the container command is `php-fpm`** (the `app` service; never for `horizon`, `scheduler`
or one-off `docker compose run` commands, which other agents use from worktrees):
1. `vendor/autoload.php` missing → `composer install --no-interaction --prefer-dist`.
2. `APP_KEY` empty in `.env` → `php artisan key:generate --force`.
3. `php artisan migrate --force` (wait for the DB; it is already healthy via `depends_on`).
4. Then exec `php-fpm`.

Add a healthcheck to `app` that passes only after bootstrap finished (e.g. a marker file written right before exec, plus php-fpm answering),
and make `horizon` and `scheduler` depend on `app` being healthy (keep their mysql/redis dependencies). Do not add any of this to nginx.
Update `README.md`: fresh-clone steps are `cp .env.example .env`, set passwords, `docker compose up -d --build`, `make:filament-user`.

## 2. Test database guard (review L2)

Tests must never run `RefreshDatabase` against a non-test database (e.g. after `config:cache`). In `tests/TestCase.php`, implement
`beforeRefreshingDatabase()` (hook called by `RefreshDatabase`) to throw a clear exception unless the default connection's database
name matches `/_testing(_[a-z0-9]+)?$/`. Also abort if the config is cached (`app()->configurationIsCached()`).
Test the guard itself without touching a real database (e.g. assert the matcher on sample names in a unit test).

## 3. Missing tests from the review

- pt_BR validation messages are active: a validation failure in a Pest test returns the Portuguese message for `required`.
- `storage/app/private` and `storage/app/public` exist and are writable inside the container.
- `UserTest` "generates time-ordered ids": remove the no-op `$this->travel(1)->seconds()` and make the assertion meaningful
  (e.g. ids generated in sequence sort in creation order, and the version nibble is 7).

## Acceptance criteria (paste real output)

1. `docker compose up -d --build app horizon scheduler nginx` → app healthy; `docker compose logs app` shows the bootstrap steps.
2. `docker compose exec app ./vendor/bin/pest` → all green.
3. `docker compose exec app ./vendor/bin/pint --test` → clean; `docker compose exec app ./vendor/bin/phpstan analyse` → no errors.
4. `curl -s -o /dev/null -w '%{http_code}' http://localhost:8090/admin/login` → `200`; `docker compose exec horizon php artisan horizon:status` → running.
5. `docker compose ps` shows `mysql` and `redis` with their **original** creation time (not recreated).
