---
inclusion: always
---

# Video Pipeline — steering

You are implementing a Laravel system that turns an approved script (JSON) into YouTube videos.
The full context lives in the repository; read it before working:

- `CLAUDE.md` — product, stack, business rules, MVP phases (source of truth).
- `docs/decisions.md` — every decision and why. Never contradict a decision.
- `docs/data-model.md` — approved tables and columns.
- `docs/contracts/script.schema.v1.json` + `docs/contracts/examples/elevator.v1.json` — the script contract.
- `docs/tasks/` — the task you were given. Do exactly that task, nothing beyond it.

## Precedence

This steering file wins over `AGENTS.md` (Laravel Boost guidelines). Use `AGENTS.md` for framework/package conventions
(Filament 5, Pest 5, Laravel 13 idioms) and the Boost `search-docs` tool for version-specific APIs, but:
every `php artisan …`, `composer …` and `vendor/bin/…` command it mentions runs **through Docker Compose** (rule 4);
`vendor/bin/pint --test` **is** required as a check (ignore the line telling you not to run it);
the `.ai/rules` directory and the skills it mentions do not exist here — ignore those references.

## Hard rules

1. **Scope.** Implement only the task you were given. If something is missing or ambiguous, stop and
   write the question in your final report instead of guessing. Do not start the next phase.
2. **No new libraries** beyond those approved in `docs/decisions.md` (and those the task names).
   If you think one is needed, list it in your report; do not install it.
3. **Never edit** `CLAUDE.md`, `docs/**`, `.kiro/**`, `AGENTS.md` or `boost.json` — not with your file tools and not through commands run inside a container. Contracts change only through a new schema version,
   decided by the project owner.
4. **Commands run only through this project's Docker Compose**, from the repository root:
   `docker compose exec app …`, `docker compose run --rm app …`, `docker compose up -d --build`, `ps`, `logs`, etc.
   Never `docker run`, `docker exec`, `docker stop/rm/kill`, `docker volume/network/system …`, never `-p`/`-f`
   to target another project, never `down -v`. Another project's MySQL (`container_mysql`, port 3306) is running on
   this machine and must never be touched. Do not run PHP, Composer or Node directly on the host.
5. **No git commits or pushes.** The orchestrator reviews and commits.
6. **Secrets** only in `.env` (never committed). Keep `.env.example` up to date with safe placeholders.

## Stack and conventions

- Laravel 13, PHP 8.5, MySQL 9.7 (host port 3307), Redis, Horizon, Filament 5 (Livewire 4), Pest 5.
- Every table: `id` UUID v7 via native `HasUuids`, `CHAR(36)` (`$table->uuid('id')->primary()`), `timestamps`.
  This includes `users`. Foreign keys with `foreignUuid()`.
- English for code, tables, columns, JSON and enum values. Filament UI labels in pt_BR.
- Files always as `disk` + `path` columns; never absolute paths in the database.
- Enums as PHP backed enums in `app/Enums`, stored as strings.
- `script_revisions`, `provider_prices`, `cost_ledger`, `budget_approvals` and `provider_quota_approvals` are immutable through Eloquent guards (decision 41): never use query-builder
  `update()`/`delete()` on them, nor `saveQuietly()`, `updateQuietly()`, `deleteQuietly()` or `Model::withoutEvents()`.
- Prices and costs as `decimal` columns, handled as strings/BCMath, never floats.
- Strict types (`declare(strict_types=1);`) in new PHP files. Final classes by default.
- Tests with Pest 5 against the MySQL `video_pipeline_testing` database (`RefreshDatabase`).
- Dates in tests: prices (`valid_from`) are São Paulo calendar dates (decision 58). Never build them from `now()->toDateString()` (UTC);
  use `now(config('app.display_timezone'))->toDateString()` or a fixed date with frozen time, or the test fails from 21:00 to 24:00.
  Every rule you implement has a test. Code must pass `pint --test` and Larastan (level in `phpstan.neon`).

## Final report (always)

End every run with a report containing:
1. What you changed (files, grouped).
2. Commands you ran to verify, with their real result (tests, pint, larastan, HTTP checks).
3. Anything not done, deviations from the task, and open questions.

## Parallel mode (agent `laravel-dev-worktree`)

You are in a git worktree, not the main checkout. Other agents work in other worktrees at the same time.

- Never run `docker compose up/down/build/exec/stop/restart`: those act on the shared stack, which runs the **main** checkout.
  For the same reason the only Boost MCP tool you may use is `search-docs` (the others read the main checkout's database).
  Single exception: `docker compose build renderer` (the `renderer` image only; the service is not running in the shared stack
  until the orchestrator starts it), then `docker compose run --rm --no-deps renderer <command>` to test it.
- Run every PHP/Composer command as a one-off container that mounts this worktree, without touching dependencies:
  `docker compose run --rm --no-deps app <command>` (MySQL and Redis are already running and reachable as `mysql` and `redis`).
- First run `docker compose run --rm --no-deps app composer install` (vendor/ is not shared between worktrees).
- Use **only your own test database**, given in the task prompt, e.g.:
  `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t03 app ./vendor/bin/pest`.
  Never use `video_pipeline_testing` or `video_pipeline` from a worktree.
- New migrations: keep timestamps in your own task's order; the orchestrator resolves ordering when merging.
