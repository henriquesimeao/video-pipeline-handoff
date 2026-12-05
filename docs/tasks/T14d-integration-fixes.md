# T14d — Phase 3 integration: review fixes

Worktree `t14b` (branch `t14b`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14b`). Same allowed paths as T14b
(no `app/Domain/Visuals/**`, `app/Jobs/Visuals/**`, `renderer/**`; call the Visuals public API only). No migration, no package.

## Medium
- **M1 failure after commit** (`VideoProduction::start`, `ProduceAction`): wrap the commit and the dispatches. On any `Throwable` after
  the video exists: clear the image queued markers of its pending visual steps (`SceneImageMarkers::clearQueued` through the Visuals
  API — if it is not public, add nothing in Visuals and instead mark the steps as described below), release the `GenerateMusic` unique
  lock, and mark the steps that were not dispatched `failed` with «Fila indisponível ao iniciar a produção; use Tentar de novo».
  Log the exception; the panel shows a notification (no 500). Also give «Retomar» a path that re-queues `pending` steps with no
  queued marker (audio, visual, music) so a stuck video can always be recovered.

## Low
- **L1** image redo/retry from the panel: check `SceneImageMarkers::isQueued()` (or the public equivalent) **before** calling
  `redo()`/`retry()` and refuse without changing anything («Já está na fila»), same order as `MusicProduction::redo`.
- **L2** `MusicProduction::resume`: check the unique lock first and flip `paused` → `pending` with a conditional update; return false
  when nothing was queued, so the «N etapas voltaram para a fila» count is right.
- **L3** each approval resumes only the steps paused for its own reason (pass `PauseReason` down).
- **L4** accepted risk (quota may count billed credits twice for a moment → pauses early, never overspends): document it in the
  `ElevenLabsInFlight` docblock.
- **L5** «Editar SEO»: send the stored `chapters_block` (hash) as a hidden field; refuse the save when it changed («O SEO foi
  atualizado enquanto você editava; reabra o formulário»).
- **L6** «Produzir» catches `Throwable` (log + notification), like redo/retry.
- **L7** note only (T14c reads per-asset cost meta: audio `cost_ledger_id`, images `cost_ledger_ids`, music `ledger_id`). Add a small
  `AssetCost::ledgerIds(Asset)` helper outside Visuals that reads all three shapes, for T14c.

## Missing tests (add all)
Real `after_commit` (sync connection with `after_commit` true; a throw while creating the visual step → no music/Gemini HTTP, no
`job_batches` row); failure after commit (M1) final state + notification + «Retomar» recovers it; modal total = sum of created step
estimates; second approval submit when only an image or the track is paused → `ApprovalNotNeeded`, one row; approving video A leaves
video B untouched; `ElevenLabsInFlight` stale running steps (audio > 270 s, music > 630 s) not counted and music fallback to track
credits; `QueueSeoBuild` `afterCommit === true`; media route Range 206 on music and 404 for a `visual` `.svg`; «Editar SEO» hints and
whitespace-only title; L1 and L2 races; L3 reason separation; L5 stale form.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t14b`); **Pint** (`pint --test`); Larastan. Real output. Do not commit.
