# T04 — Script importer (domain service, no UI)

Phase 1, task 4. Depends on T02. **Runs in parallel with T03** in its own git worktree (agent `laravel-dev-worktree`,
test database `video_pipeline_testing_t04`). Read `.kiro/steering/project.md` (including "Parallel mode"), the contract
`docs/contracts/script.schema.v1.json` (its top-level `description` lists importer rules), `docs/data-model.md` and
`docs/decisions.md` — especially decisions 3, 25, 26, 27, 34, 35, 36.

**Out of scope:** any Filament page (T05), any migration change (if T02's schema blocks you, stop and report),
any package other than `opis/json-schema`.

## 1. Library

Install `opis/json-schema` ^2.6 (decision 21). Validate with draft 2020-12 semantics and **format assertions on** (`uri`, `date`).

## 2. Service

`App\Domain\Scripts\ScriptImporter` with `import(string $json): ImportResult` (final readonly DTO in the same namespace).
`ImportResult`: `bool $ok`, `?Script $script`, `?ScriptRevision $revision`, `list<ImportIssue> $errors`, `list<ImportIssue> $warnings`.
`ImportIssue`: `string $code` (stable, snake_case, English, e.g. `language_mismatch`), `string $message` (pt_BR, human),
`?string $path` (JSON Pointer, e.g. `/scenes/3/visual/params/year`), `?string $sceneId` (e.g. `s004`, filled whenever the
path is inside `scenes[i]`), `?string $shortId`.

The contract file is the source of truth: load it from `docs/contracts/script.schema.v1.json` through a config value
(`config/pipeline.php` → `contracts.script.1`), never copy it into `app/`. Schema selection by the **major** of `schema_version`;
any other major → error `unsupported_schema_version`.

Pipeline (collect **all** errors of a stage before returning; do not stop at the first):

1. **Parse.** Invalid JSON → error `invalid_json` with the parser message. Root must be an object.
2. **Schema.** Validate against the contract. Map every Opis error to an `ImportIssue` with its JSON Pointer and a pt_BR message
   (cover at least: required, additionalProperties, pattern, enum, type, minLength/maxLength, minimum/maximum, format, uniqueItems,
   minItems/maxItems, the `if/then` rules for visual types and for `format: short`). Stop here if there are schema errors.
3. **Business rules → errors** (codes in parentheses):
   - channel exists and is not soft-deleted (`channel_not_found`);
   - `language` equals the channel's language (`language_mismatch`, decision 26);
   - `scene_id` values unique (`duplicate_scene_id`); `source_id` values unique (`duplicate_source_id`); `short_id` values unique
     (`duplicate_short_id`) — decision 36;
   - every `shorts[].scene_ids` entry exists in `scenes` (`unknown_scene_in_short`);
   - every `scenes[].source_ids` entry exists in `sources` (`unknown_source`);
   - `visual.type = template`: `Template::resolveFor($channel, $key)` finds it (`unknown_template`, decision 34) and
     `visual.params ?? {}` validates against its `params_schema` (`invalid_template_params`, one issue per params error, with path);
   - revisions (decisions 25 and 36):
     - no `script_id` and `revision` > 1 → `revision_without_script`;
     - `script_id` given but no such script → `script_not_found`;
     - `script_id` given and `channel_id` or `format` differs from the stored script → `script_identity_changed`;
     - `script_id` given and `revision` ≠ `current_revision + 1` → `revision_out_of_sequence` (message says which number is expected);
     - checksum already stored in **any** `script_revisions` row → `duplicate_payload` (message names the script title and revision).
4. **Warnings** (import still succeeds; decision 26):
   - narration length vs `target_duration_sec` outside ±20%, at 150 words per minute (`duration_mismatch`, message shows estimated vs target in minutes:seconds);
   - `visual.type = character` on a channel without character (`character_scene_without_character`, per scene);
   - `character.pose` not in the channel character's `poses` (`unknown_pose`, per scene). Ignore `character` objects entirely when the
     channel has no character (the contract says they are ignored).
5. **Persist** (only with zero errors), in one DB transaction, locking the script row (`lockForUpdate`) when adding a revision:
   - new script: id = new UUID v7 (`Str::uuid7()` or the model's `HasUuids`), `channel_id`, `title`, `format`, `current_revision = 1`;
   - new revision of an existing script: update `title` and `current_revision`;
   - `ScriptRevision`: `revision`, `schema_version`, `payload` (the decoded JSON exactly as imported), `checksum`, `imported_at = now()`,
     `warnings` (array of the warning issues, or null when none).

**JSON objects vs arrays (note from T02):** the model `array` casts turn `{}` into `[]`. Always validate with objects decoded from
JSON text (`json_decode($json)` without `true`): for the script use the raw input; for a template use
`json_decode($template->getRawOriginal('params_schema'))`, never the cast array. Test a template whose `params_schema` contains `{}`
(e.g. `"properties": {}`) and a script with `"params": {}`.

**Concurrency:** `script_revisions.checksum` is UNIQUE in the database (decision 36). Two imports of the same new JSON can both pass
the application check; catch the unique violation on insert and return `duplicate_payload` (roll back the new script). Test it.

**Factory (T02 review L2):** switch `ScriptRevisionFactory` to your canonical checksum class and make its default payload a complete,
**contract-valid** script (based on the example), with a test that validates the factory payload against the schema.

**Checksum:** sha256 hex of the *canonical* JSON — decode, sort object keys recursively (lists keep their order), encode with
`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION`. Whitespace or key-order differences must not change it.
Put it in its own small class so T05 and later phases reuse it.

## 3. Tests (Pest 5; fixtures in `tests/Fixtures/scripts/`)

- `docs/contracts/examples/elevator.v1.json` imports OK against a channel created with the example's fixed channel id (use factories,
  not `DemoSeeder`), a character with poses `pointing, explaining, thinking, waving`, and the seeded templates; check script, revision,
  checksum, `current_revision = 1`, no errors.
- One test per error code above and per schema error family (use small fixture mutations of the example, built in the test).
- Errors inside a scene carry `sceneId`; several errors are returned together.
- Each warning code; warnings stored on the revision; import still OK.
- Revision flow: import v1 → re-import with `script_id` + `revision: 2` OK, title updated; `revision: 2` again → out of sequence or duplicate;
  `revision: 4` → out of sequence; changed `format` → identity changed.
- Same JSON with different whitespace/key order → `duplicate_payload`.
- Unknown `schema_version` major (e.g. `2.0.0`) → `unsupported_schema_version`.
- Channel-specific template overrides the global (params validated against the channel's schema).
- Nothing is persisted when there is any error (counts unchanged).

## Acceptance criteria (paste real output in the report; run from the worktree with your own DB)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t04 app ./vendor/bin/pest` → all green (T01/T02 tests included).
2. `docker compose run --rm --no-deps app ./vendor/bin/pint --test` → clean.
3. `docker compose run --rm --no-deps app ./vendor/bin/phpstan analyse` → no errors.
4. Report lists the full table of codes → pt_BR messages.
