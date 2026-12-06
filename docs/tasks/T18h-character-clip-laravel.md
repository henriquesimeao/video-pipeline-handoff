# T18h — Laravel follow-up for the renderer clip contract (T18g)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: small closed list). Worktree `t18h` (agent `laravel-dev-worktree`, test DB
`video_pipeline_testing_t18h`), from `main` (T18a + T18b/T18g merged). Read the `/probe`, `character_clip` and `/health` sections of
`renderer/templates/hyperframes/README.md` and `app/Domain/Render/**`, `app/Domain/Visuals/CharacterClipChooser.php`. PHP only.

- **Hash**: a `character_clip` scene's input hash includes `/health` `clip_fit` (both engines). Missing `clip_fit` → planning of clip scenes
  blocked like a missing engine version (pt_BR message); other templates unaffected. Golden test: hashes of non-clip scenes unchanged.
- **1.25× rule on frames**: `CharacterClipChooser` uses `frames / fps` (not `duration_ms`, which for Matroska includes the audio tail);
  `duration_ms` stays for display.
- **Types**: `clip_frames` sent as JSON int and `clip_fps` as JSON number (already cast in `ScenePlanner` — add a request-body test).
- **503 `busy` at submit**: scene submit answering 503 `busy` with `Retry-After` is released and retried (not failed), within the existing
  deadlines.
- **Probe 503 `busy`** in `CharacterClips::add`: retry up to 3× honouring `Retry-After`, then a clear pt_BR error.

Tests for each item. Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report with real output.
