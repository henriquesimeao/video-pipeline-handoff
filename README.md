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
# Also set RENDERER_TOKEN (compose refuses to start without it): e.g. `openssl rand -hex 32`. API keys (ELEVENLABS_API_KEY,
# GEMINI_API_KEY) go only in .env, never in commits or chats.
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

## Importing a script

Scripts come from the Claude skill as JSON (contract: `docs/contracts/script.schema.v1.json`).

1. **Find the channel id.** In *Cadastros → Canais*, copy the channel's ID (copy button). The skill puts it in `channel_id`.
2. **Import.** In *Roteiros → Importar roteiro*, either upload the `.json` file (up to 2 MB; it is read and discarded)
   or paste the JSON in *Colar JSON* (up to 150 KB; the browser cuts longer pastes, so use the file upload for big
   scripts). Fill only one of them, then click *Importar*. An uploaded file is discarded after every attempt,
   including refused ones: select it again to retry. If a request still gets too large for the panel (1 MB, mostly
   from pasting several times), the page answers *A requisição ficou grande demais…*: use the file upload.
   - Errors: nothing is saved. They are listed on the page, grouped as general errors, then by scene (`s004`),
     then by short (`sh01`), each with its JSON path. The page lists the first 200 errors and says how many more
     there are. A pasted text stays in the field so you can fix it there.
   - Success: you go to the script's page. Warnings (estimated duration off by more than 20%, unknown pose,
     character scene in a channel without character) do not block the import; they are shown in a notification
     and stay listed on the revision.
3. **Find the script id.** On the script's page (*Roteiros → Roteiros → Ver*), the header shows
   *ID do roteiro (script_id)* with a copy button.
4. **New revision.** Send the same JSON back with `"script_id": "<that id>"` and `"revision"` = current revision + 1
   (the page header shows the current one), and import it the same way. The first import of a script has no
   `script_id` and `"revision": 1`. Revisions are immutable: the same content cannot be imported twice, and a
   revision cannot change the channel or the format.

The script's page lists every revision; *Ver* on a row shows that revision's warnings, scenes (with word count and
estimated duration at 150 words per minute), totals, shorts and sources. Poses are shown only when the channel has a
character that is not deleted, since the importer ignores them otherwise. *Baixar JSON* downloads the shown
revision as `<title-slug>.r<revision>.json`.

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
