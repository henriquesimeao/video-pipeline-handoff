# T05b — Import page and script views: fixes from the T05 review

Phase 1. Depends on T05 (merged with T04b). Worktree `t05b` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t05b`).
**Runs in parallel with T04c:** touch only `app/Filament/Pages/**`, `app/Filament/Resources/Scripts/**`, `README.md` and tests.
Do not touch `app/Domain/Scripts/**`, `app/Rules/**` nor the catalog resources (T04c works there).

## Fixes

- **M1 — large paste gives a 500.** Livewire's `livewire.payload.max_size` (1 MB) throws `PayloadTooLargeException` before validation;
  the pasted text travels in the request and, after a first attempt, in the snapshot too. Add `->maxLength(400_000)` on the textarea
  (HTML `maxlength` + server rule) with the message "Texto grande demais para colar (máx. 400 KB): use o envio de arquivo.";
  cap the stored `importErrors` (first 200 issues + total count shown: "… e mais N erros"). Do not raise the Livewire limit.
- **L1 — HTML in notifications.** Escape every interpolated value (`e()`) in notification titles/bodies (script title, warning messages
  that contain pose/channel/character names).
- **L2 — warnings on one line.** Render the warning list in the notification as real lines (e.g. `<br>` between **escaped** items, or a
  list), and test the rendered body.
- **L3 — rejected upload stays on disk.** Delete the temporary upload on every path (validation failure included). Test it.
- **L4 — lists load full payloads.** `ScriptsTable` and `RevisionsRelationManager` select only the columns they show
  (`id, script_id, revision, schema_version, imported_at, warnings, checksum`), never `payload`.
- **L5 — pose shown for channels without character.** Hide pose (show "—") when the script's channel has no character (or it is
  soft-deleted), consistent with the importer ignoring `character` objects there.
- Keep the short duration including the `hook` (accepted), labelled "com hook".

## Missing tests from the review

- XSS on the view page: title, section, narrations, short title, source title and a stored warning containing `<script>`/`<img …>` are
  escaped; notification title escaped (after L1).
- Paste size limit message (M1); `importErrors` cap.
- BOM file uploaded through the page imports fine (T04b strips it).
- Decision 45 through the download: import params `{"zoom": 1.0, "ratio": 0.5}` (with a template allowing them), "Baixar JSON" file has
  the revision's checksum and re-import gives `duplicate_payload`.
- Guests are redirected from the scripts list, the view page and the download.
- `?revision=abc` falls back to the latest revision.
- Upload rejected by MIME type (binary named `.json`).
- Temporary file removed after a rejected upload (L3).

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t05b app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
