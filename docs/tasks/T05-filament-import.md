# T05 — Filament: script import screen and script views

Phase 1, task 5 (last of Phase 1). Depends on T03 and T04. Agent `laravel-dev-worktree` (parallel mode). Read `.kiro/steering/project.md`, `docs/decisions.md`
(23, 24, 25, 26, 35, 36) and the T04 code (`App\Domain\Scripts\ScriptImporter`, `ImportResult`, `ImportIssue`).
Use Boost `search-docs` for Filament 5 APIs.

**Out of scope:** changes to importer rules (if the importer needs a change, report it), any migration, any package, Phase 2 (audio).

## 0. Notes from the T04 review (read before coding)

- **Runs in parallel with T03b and T04b** (worktree, test DB `video_pipeline_testing_t05`). Do not touch `app/Domain/Scripts/**`
  (T04b) nor `app/Filament/Resources/{Channels,Voices,Characters,Templates,ProviderPrices}/**` (T03b).
- **"Baixar JSON":** build it from `json_decode($revision->getRawOriginal('payload'))` (objects, so `{}` stays `{}`), pretty-printed.
  MySQL JSON columns reorder keys, so never assert byte equality with the original file; assert the canonical checksum
  (`ScriptChecksum::forJson()` of the download equals the revision's checksum).
- **General vs scene errors:** issues with `path` null or `''` are general. Show `invalid_template_schema` among the general errors
  (once per template key, the fix is in the Templates panel), even though it carries a `sceneId`.
- `duplicate_scene_id` carries the repeated id as `sceneId`: it is shown in that scene's group (expected).
- Importing the example as-is returns a `duration_mismatch` warning (shortened example vs 25:00 target): the "paste the example"
  test must expect success **and** the warning notification.
- UTF-8 BOM is stripped by the importer (T04b); do not duplicate it in the page.

## 1. Import page — "Importar roteiro" (navigation group "Roteiros")

- A custom Filament page with two input modes (decision 23), exactly one must be filled:
  - **Arquivo**: file upload, `.json` only, max 2 MB, read directly from the temporary upload (do not keep the file on disk).
  - **Colar JSON**: large monospace textarea.
- Action **"Importar"** calls `ScriptImporter::import()`.
  - **Errors:** nothing is saved; show them on the page (not only a toast), grouped: general errors first, then one group per scene
    (`s004`), then per short (`sh01`). Each line: pt_BR message + JSON path in small monospace text. Keep the pasted text so the user can fix it.
  - **Success:** success notification ("Roteiro importado: <título> — revisão N"), plus a warning notification when there are warnings,
    then redirect to the script's view page.
- Helper text explains: first import without `script_id`; new revisions send `script_id` and `revision` = current + 1.

## 2. Scripts resource — read-only (navigation group "Roteiros")

No create/edit/delete actions anywhere (revisions are immutable; scripts change only by importing).

- **List:** title, channel, format (enum label), current revision, last import date (display timezone), warnings count of the latest
  revision (badge, amber when > 0). Filters: channel, format. Header action linking to the import page.
- **View page:**
  - Header: title, channel, format, current revision, **script id with a copy button** (the Claude skill needs it for new revisions).
  - Revisions relation table: revision, schema_version, imported_at, short checksum (first 12 chars, full on hover/copy), warnings count.
  - Latest revision details (and the same view for any selected revision):
    - Warnings list (from `script_revisions.warnings`), with scene ids.
    - Scenes table: scene_id, section, narration excerpt (first ~80 chars, full on expand), word count, estimated duration at
      150 wpm (m:ss), visual type and template key, character pose (or "—").
    - Totals: scenes, words, estimated duration vs target duration.
    - Shorts table: short_id, title, scene ids, estimated duration.
    - Sources list with links (open in new tab, `rel="noopener noreferrer"`).
    - Action "Baixar JSON": downloads the revision payload as `<slug-do-título>.r<revision>.json` (pretty-printed).

## 3. Tests (Pest 5 + Filament/Livewire testing)

- Import page renders; requires exactly one of file/paste.
- Paste the example (`docs/contracts/examples/elevator.v1.json`) with a matching channel (factories, fixed channel id) → script created,
  redirect to view, success notification.
- Upload the same example as a file (fake upload) → works the same.
- Invalid JSON → error shown on page, nothing persisted, textarea keeps the content.
- An error inside a scene is shown under that scene's group.
- Import with warnings → success + warning notification; view page lists the warnings.
- New revision via paste (script_id + revision 2) → view shows two revisions.
- Scripts resource: no create/edit/delete actions; list filters work; view shows the scenes table and totals;
  "Baixar JSON" returns the payload.

## Acceptance criteria (paste real output)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t05 app ./vendor/bin/pest` → all green (all Phase 1 tests).
2. `docker compose run --rm --no-deps app ./vendor/bin/pint --test` → clean; `… app ./vendor/bin/phpstan analyse` → no errors.
3. Manual smoke with curl is not enough for Livewire; rely on the Filament tests above.
4. Report includes a short "how to use" for the README (import, find script id, new revision) — and add it to `README.md`.
