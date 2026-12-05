# T04b — Importer fixes from the T04 review

Phase 1. Depends on T04. **Runs in parallel with T03b and T05** in its own worktree (agent `laravel-dev-worktree`,
test database `video_pipeline_testing_t04b`). Touch only `app/Domain/Scripts/**`, `database/factories/ScriptRevisionFactory.php`
and tests. Do not touch `app/Filament/**` (T03b and T05 work there).

## 1. Checksum vs stored payload (review M1) — decision 45

The `array` cast stores `1.0` as `1`, so `ScriptChecksum::forPayload($revision->payload)` can differ from `$revision->checksum`,
and a downloaded payload could be re-imported as a new script. Fix in `ScriptChecksum`: during canonicalization, **convert every
float with an integral value to int** (`1.0` → `1`, `-0.0` → `0`), as JSON Schema does (it treats `1.0` as an integer). Keep
`JSON_PRESERVE_ZERO_FRACTION` for non-integral floats only where relevant. Tests:
- `{"zoom": 1.0}` and `{"zoom": 1}` have the same checksum.
- Round trip: import a script with `visual.params: {"zoom": 1.0, "ratio": 0.5}` (template schema allowing them) → the stored revision's
  `ScriptChecksum::forPayload($revision->payload)` **and** `ScriptChecksum::forJson($revision->getRawOriginal('payload'))` equal
  `$revision->checksum`; re-importing the downloaded payload (built from the raw original) gives `duplicate_payload`.

## 2. Self-referencing `params_schema` (review M2)

A template schema such as `{"$ref": "#"}` or `{"$defs": {"a": {"$ref": "#/$defs/a"}}, "$ref": "#/$defs/a"}` may recurse forever.
In `validateParams`, also catch `\Error` (stack overflow on PHP 8.5) and any `\Throwable` from Opis other than the expected ones, and
map them to `invalid_template_schema`. Add tests with both schemas; the import must return errors, never throw. If Opis loops without
throwing (no stack error), add a guard that detects `$ref` cycles before validating and report `invalid_template_schema`.

## 3. Smaller fixes

- **L1:** a unique violation that is neither the checksum index nor `(script_id, revision)` → generic `import_conflict` error
  ("Conflito ao gravar a importação; tente novamente."), not `revision_out_of_sequence`.
- **L2:** a channel whose character is soft-deleted: load it `withTrashed()`; if trashed, add one warning `character_deleted`
  ("O personagem «{nome}» do canal foi excluído: cenas de personagem ficarão sem personagem até restaurá-lo ou trocar no canal.")
  and skip the per-scene pose checks. Test it.
- **L3:** `DB::transaction($callback, 3)` so deadlocks (1213) and lock wait timeouts (1205) are retried; anything still failing returns
  `import_conflict` instead of a 500. Test with a simulated deadlock exception.
- **UTF-8 BOM:** strip a leading BOM in `import()` before parsing (Windows editors). Test it.
- **General issues:** normalize `root_not_object` to `path: null` like other document-level issues.

## 4. Missing tests from the review

- Soft-deleted channel template falls back to the global one; soft-deleted global → `unknown_template` (importer level).
- `script_id` with `revision: 1` when current is 1 → `revision_out_of_sequence`.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t04b app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors (`docker compose run --rm --no-deps app …`).
3. Report updates the code → message table with the new codes (`import_conflict`, `character_deleted`).
