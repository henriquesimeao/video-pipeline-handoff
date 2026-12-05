# T03 — Filament: catalog CRUD (voices, characters, channels, templates, provider prices)

Phase 1, task 3. Depends on T02. **Runs in parallel with T04** in its own git worktree (agent `laravel-dev-worktree`,
test database `video_pipeline_testing_t03`). Read `.kiro/steering/project.md` (including "Parallel mode"), `docs/data-model.md`,
`docs/decisions.md`, and use the Boost `search-docs` tool for Filament 5 APIs — do not rely on Filament 3/4 memory.

**Out of scope:** the script import screen and script/revision views (T05), the importer logic (T04), any new package,
any migration change (if T02's schema seems wrong, stop and report).

## General

- All labels, navigation and messages in **pt_BR** (models stay English). Navigation group **"Cadastros"**.
- Dates shown in `config('app.display_timezone')` (America/Sao_Paulo).
- Soft-deleted records: `TrashedFilter`, restore and force-delete actions only where the DB allows (FK restrict makes
  force-delete fail when referenced — catch it and show a friendly notification instead of a 500).
- JSON columns: the model `array` casts turn `{}` into `[]` (T02 review M4). Fill the form from
  `json_encode(json_decode($record->getRawOriginal('<column>')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`
  and save `json_decode($text)` (objects, **not** `true`), so `{}` survives an edit. Test it with `"properties": {}`.
- JSON columns edited as a **validated JSON text field** (must parse to an object; pretty-printed when loaded). Use a
  Filament 5 code-editor field if it exists in the installed version (check with search-docs), else a monospace textarea.
- One Filament Resource per model, in `app/Filament/Resources/…`, following the Filament 5 generator structure (`make:filament-resource`).

Unique values held by soft-deleted records (decision 39): slug, voice and template key stay reserved. When validation fails because of
a soft-deleted record, the message says so and tells the user to restore it (e.g. "Já existe um canal excluído com este slug — restaure-o
na lista de excluídos").

## Resources

**Vozes (`Voice`)** — form: name, provider (select, only `elevenlabs` for now), provider_voice_id, model_id, language (BCP 47 regex
`^[a-z]{2,3}(-[A-Z]{2})?$`), settings (JSON), pronunciation_dict (optional). Table: name, provider, provider_voice_id, model_id, language,
channel using it (or "—"), searchable by name/provider_voice_id.

**Personagens (`Character`)** — form: name, bible (textarea), sprite_disk (select from configured filesystem disks), sprite_path,
poses as two fields mapped to the `poses` JSON shape from T02: `poses` (tags input, each `^[a-z0-9_]+$`, at least one) and `mouths`
(checkbox list A–H and X, default all). Table: name, number of poses, channels using it.

**Canais (`Channel`)** — form sections:
- Identity: name, slug (auto from name on create, editable, unique, `^[a-z0-9-]+$`), language (BCP 47).
- Voice and character: voice select **showing only voices not used by another channel** (plus the current one on edit; decision 28),
  character select (optional, "Sem personagem").
- Production: default_renderer (select from the `Renderer` enum labels), budget_long_usd and budget_short_usd (≥ 0, 2 decimals, "US$").
- Content: bible (textarea), style (JSON), youtube_channel_ref (optional).
Table: **id with a copy button** (decision 24, the UUID the Claude skill needs), name, slug, language, voice, character (or "—"),
renderer badge, budgets. Default sort by name.

**Templates (`Template`)** — form: channel select (optional; empty = "Global"), key (`^[a-z0-9_]+$`), params_schema (JSON; must be an object).
Validation of decision 34: key unique among globals, and unique within the same channel. Table: key, scope (Global or channel name),
filter by scope. Note in the form's helper text: a channel template with the same key overrides the global one for that channel.

**Preços (`ProviderPrice`)** — **create, list and delete; never edit** (decision 40). Delete is allowed while the price is unused: add
`ProviderPrice::isInUse(): bool` delegating to an injectable `App\Domain\Costs\PriceUsage` interface (container-bound implementation
returns false for now; Phase 2 checks `cost_ledger`) and show the delete action only when it is false. `ProviderPrice` is `final`, so tests
swap the `PriceUsage` binding instead of mocking the model.
Form: provider, sku, unit_type, unit_price_usd (≥ 0, up to 6 decimals), valid_from (date). Unique (provider, sku, valid_from) with a
pt_BR message. Table: provider, sku, unit_type, unit_price_usd, valid_from, and a **"Vigente"** badge on the row that
`ProviderPrice::currentFor()` returns for its provider+sku today. Filters by provider. Helper text: "Para mudar um preço, crie um novo
registro com nova data de vigência."

## Tests (Pest 5 + Livewire/Filament testing helpers)

For each resource: list page renders and shows records; create succeeds with valid data; required-field and format validation errors;
edit succeeds (except prices); soft delete + restore (where applicable). Plus:
- Channel voice select excludes voices used by other channels **including soft-deleted channels** (decision 39; `Voice::channel()` hides
  trashed ones, so query with `withTrashed`); saving a channel with a taken voice fails validation with a pt_BR message, never a DB error.
- Channel table exposes the id for copying.
- Template uniqueness (global duplicate, same-channel duplicate fail; channel + global same key passes), counting soft-deleted rows,
  **also on edit**: changing the key, or switching a channel template to Global when a global with that key exists, fails validation.
- Prices: no edit action exists anywhere; delete works for an unused price and is hidden when `PriceUsage` says it is in use (swap the binding); "Vigente" badge on the right row.
- Force-deleting a voice used by a channel shows a notification and keeps the record.
- Invalid JSON in a JSON field shows a validation error.

## Acceptance criteria (paste real output in the report; run from the worktree with your own DB)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t03 app ./vendor/bin/pest` → all green (T01/T02 tests included).
2. `docker compose run --rm --no-deps app ./vendor/bin/pint --test` → clean.
3. `docker compose run --rm --no-deps app ./vendor/bin/phpstan analyse` → no errors.
4. Report lists every Filament 5 API you were unsure about and how you confirmed it (search-docs query).
