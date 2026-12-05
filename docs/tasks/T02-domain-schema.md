# T02 — Phase 1 domain schema: migrations, enums, models, factories, seeders

Phase 1, task 2. Depends on T01. **Runs in parallel with T01b** in its own git worktree (agent `laravel-dev-worktree`):
test database `video_pipeline_testing_t02` and dev database `video_pipeline_t02` (both already created by the orchestrator). Read `.kiro/steering/project.md`, `docs/data-model.md` and `docs/decisions.md` first.
`docs/data-model.md` is the source of truth for tables and columns: implement exactly what it says for the tables below.

**In scope (Phase 1 tables only):** `voices`, `characters`, `channels`, `templates`, `scripts`, `script_revisions`, `provider_prices`.
**Out of scope:** `videos`, `pipeline_steps`, `assets`, `cost_ledger`, `budget_approvals` (Phase 2+), any Filament resource (T03),
the importer (T04).

## 1. Migrations

General: `$table->uuid('id')->primary()`, `timestamps()`, FKs with `foreignUuid()->constrained()`; `restrictOnDelete()` on all FKs
(soft deletes are the way to remove things). JSON columns as `json`. Money as `decimal` with the precision in the data model.

| Table | Notes beyond the data model |
|---|---|
| `voices` | columns: name, provider (default `elevenlabs`), provider_voice_id, model_id, language, settings (json), pronunciation_dict (nullable). `softDeletes()` |
| `characters` | name, bible (text), sprite_disk, sprite_path, poses (json). `softDeletes()` |
| `channels` | name, slug (**unique**), language, voice_id (**unique** FK), character_id (nullable FK), default_renderer, style (json), bible (text), youtube_channel_ref (nullable), budget_long_usd, budget_short_usd (`decimal(8,2)`). `softDeletes()` |
| `templates` | channel_id (nullable FK), key, params_schema (json). `softDeletes()`. Index on (channel_id, key). Uniqueness rule (decision 34): `key` unique per channel **and** unique among globals (channel_id null) — MySQL unique indexes ignore NULLs, so enforce globals with a generated column or in the model (and test it) |
| `scripts` | channel_id FK, title, format, current_revision (unsigned int). The `id` equals the `script_id` in the JSON |
| `script_revisions` | script_id FK, revision (unsigned int), **unique (script_id, revision)**, schema_version, payload (json), checksum (`char(64)`, sha256 hex), imported_at (datetime), warnings (json, nullable) |
| `provider_prices` | provider, sku, unit_type, unit_price_usd `decimal(12,6)`, valid_from (date). **Unique (provider, sku, valid_from)** |

## 2. Enums (`app/Enums`, string-backed)

- `Renderer`: `hyperframes`, `remotion`.
- `ScriptFormat`: `long`, `short`.
Each enum gets a `label()` method returning the pt_BR label for Filament (e.g. `Longo`, `Short`).

## 3. Models (`app/Models`)

`HasUuids` + `HasFactory` on all; `SoftDeletes` where the table has it. Explicit `$fillable` (no `$guarded = []`), `casts()` method:
JSON columns → `array`, enums → enum classes, decimals → `decimal:2` / `decimal:6`, dates → `date` / `datetime`.

Relations:
- `Channel` belongsTo `Voice`, belongsTo `Character` (nullable), hasMany `Template`, hasMany `Script`.
- `Voice` hasOne `Channel`. `Character` hasMany `Channel`.
- `Template` belongsTo `Channel` (nullable). Add a static/query method `Template::resolveFor(Channel $channel, string $key): ?Template`
  implementing decision 34 (channel template wins over global with the same key; soft-deleted ones never resolve).
- `Script` belongsTo `Channel`, hasMany `ScriptRevision`, plus `latestRevision()` relation.
- `ScriptRevision` belongsTo `Script`. **Immutable:** once created it can never be updated (throw a domain exception from the model's
  `updating` event). Deleting is also forbidden.
- `ProviderPrice`: **immutable** once created (same mechanism) — rule from the data model: never edit an old price, create a new one.
  Add `ProviderPrice::currentFor(string $provider, string $sku, ?CarbonInterface $at = null): ?ProviderPrice` returning the row with the
  greatest `valid_from <= $at` (default today).

Domain exceptions go in `app/Exceptions/` (e.g. `ImmutableRecordException`).

## 4. Factories and seeders

- Factories for every model, producing valid data (UUID v7 ids, valid BCP 47 language like `en-US`, `poses` shaped as below).
- `characters.poses` shape (document it in the model docblock):
  `{"poses": ["neutral", "pointing", ...], "mouths": ["A","B","C","D","E","F","G","H","X"]}`.
- `DatabaseSeeder`: **remove the skeleton's `test@example.com` user** (it would be a panel login with a known password; review M2 of T01).
  The single admin is created only with `make:filament-user`. `DatabaseSeeder` calls:
  - `TemplateSeeder` (all environments): global templates
    - `timeline` — params_schema: object, `additionalProperties: false`, required `year` (string, 1–20 chars) and `label` (string, 1–120 chars).
    - `labeled_diagram` — object, `additionalProperties: false`, required `diagram` (string, pattern `^[a-z0-9_]+$`), optional `highlight` (same pattern).
    Both schemas declare `"$schema": "https://json-schema.org/draft/2020-12/schema"`. Seeder is idempotent (re-running does not duplicate).
  - `ProviderPriceSeeder` (all environments, idempotent) with the reference prices from `CLAUDE.md`, `valid_from` 2026-12-05:
    - elevenlabs / `tts-pro-credit` / unit `1k chars` / 0.165000 (US$ 99 ÷ 600k credits × 1000)
    - anthropic / `claude-opus-5-5-input` / `1M tokens` / 4.000000
    - anthropic / `claude-opus-5-5-output` / `1M tokens` / 20.000000
    - google / `veo-3-1-lite` / `second` / 0.050000
  - `DemoSeeder` (**only** when `app()->environment('local')`): one voice, one character with poses `neutral, pointing, explaining,
    thinking, waving` and mouths `A–H, X`, and one channel **with the fixed id `019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b`**
    (the `channel_id` of `docs/contracts/examples/elevator.v1.json`), language `en-US`, renderer `hyperframes`, budgets 20.00 / 1.00.

## 5. Tests (Pest 5, `tests/Feature/Domain/…` or similar)

At least:
- Every model's id is a UUID v7; factories create valid records.
- `channels.slug` unique; `channels.voice_id` unique (a second channel with the same voice fails).
- Template uniqueness: two globals with the same key fail; two templates with the same key in the same channel fail;
  same key in a channel and in globals is allowed. `Template::resolveFor` returns the channel one when both exist, the global otherwise,
  `null` when none, and ignores soft-deleted rows.
- `ScriptRevision`: unique (script_id, revision); updating or deleting throws.
- `ProviderPrice`: updating throws; `currentFor` picks the right row across several `valid_from` dates and returns null before the first.
- Enums cast correctly; JSON columns round-trip as arrays.
- Seeders are idempotent (running twice keeps the same counts); `DemoSeeder` does nothing outside `local`.

## Acceptance criteria (paste real output in the report)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_t02 app php artisan migrate:fresh --seed` succeeds (local env → demo data present, channel id above exists, no `test@example.com` user).
2. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t02 app ./vendor/bin/pest` → all green (T01 tests included).
3. `docker compose run --rm --no-deps app ./vendor/bin/pint --test` → clean.
4. `docker compose run --rm --no-deps app ./vendor/bin/phpstan analyse` → no errors.
5. Report lists any deviation from `docs/data-model.md` (there should be none) and any open question.
