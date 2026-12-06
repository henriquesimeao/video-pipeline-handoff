# T14f — T14c review fixes (render orchestration)

Phase 3. Worktree `t14c` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14c`). Branch `t14c` already has T14c committed
(`99e56e4`) and main merged (`fa78a8d`). Read `docs/tasks/T14c-render-orchestration.md`, the contract in
`renderer/templates/hyperframes/README.md` ("Cuts and fades", `/assemblies`) and `renderer/lib/scene-timing.mjs` (`sceneTimeline`). Do not
touch `renderer/**` or `compose.yaml`. Everything else in `app/**`, `config/**`, `resources/**`, `tests/**` may change. No new migration
(store new facts in `assets.meta` / `steps` columns that exist), no packages. Tests never call real services.

## High
**H1. Render out of sync with changed inputs.**
1. `VideoAssemblyRunner::assembly()`: re-plan (`ScenePlanner`) and require, for every scene, a `render` asset whose `input_hash` equals the
   planned one. Mismatch → assembly step `failed` «A cena {scene_id} mudou durante o render: use «Renderizar de novo».», nothing submitted.
2. While `RenderProduction::isInProgress()`: «Refazer áudio», «Refazer imagem», «Refazer trilha» and their «Tentar de novo» are disabled
   (tooltip «Aguarde o render terminar.») and the services refuse server-side too (same message as a notification).
3. Stale final: the final asset stores `meta.scene_hashes` (scene_id → input_hash) and `meta.narration_sha256`. `RenderProduction::finalIsStale(Video)`
   compares them with the current plan / narration file. The page shows «Vídeo final desatualizado: renderize de novo» and
   `Video::canUpload()` is false when stale. Do not change the video status automatically.
4. `NarrationAssembler`: write the new `narration.wav` to a temp name and rename (never rewrite in place).

## Medium
**M1. Tail after the last word.** `pipeline.render.tail_ms` (default 1000, env `RENDER_TAIL_MS`). `cut_N = narration_ms + tail_ms`; last scene
`fade_out_ms = min(max_fade_ms, tail_ms)` (drop `last_fade_out_ms`); fades everywhere ≤ `max_fade_ms`. Total frames = `round((narration_ms + tail_ms) × 30 / 1000)`. Store the service's
`padded_ms` in the final meta. Update `SceneTimelineTest` and the T14c spec line about "last ends at the narration end" is superseded.

**M2. Deadline from the service start.** The max wait (`pipeline.render.max_wait_seconds`) counts from the status `started_at` (ISO, present once the
job runs); while `queued`, keep polling with `release()` up to a separate `pipeline.render.max_queue_wait_seconds` (default 21600) from submit. Keep
`retryUntil()` consistent with both. On «Renderizar de novo», if the previous id is still `queued`/`running` in the service, attach to it
instead of submitting a new attempt id (there is no cancel endpoint).

**M3. O(N) planning.** Compute the timing for the whole video once per job and build variables/hash only for the scene being rendered;
memoise the template-folder hash and the logo checksum per plan. A test with a query counter: planning one scene of a 200-scene video runs
a bounded number of queries (independent of N).

**M4. Render ids per step.** `scene-<input_hash[0:40]>-<step id without dashes>-a<attempt>` (≤ 128 chars). Reuse across videos still
happens through the asset hash lookup, never through a shared service job.

## Low
- **L1** «Renderizar de novo» with an unchanged scene whose reusable asset is the video's own: keep that asset, mark the step `done`, no new row.
- **L2** `AssemblyStatus` (and the scene status) read `error_code`; `RenderErrorMessage` maps codes to pt_BR (`frame_mismatch`, `fps_mismatch`,
  `narration_longer_than_video`, `scene_mismatch` → «…: use «Renderizar de novo».»; `interrupted` → «O renderizador reiniciou: use «Renderizar
  de novo».»; `music_too_short`, `invalid_media`, unknown → the service text). Final meta stores `narration_ms`, `padded_ms`, `trimmed_ms`,
  measured `frames`, and warnings as `{code, message}`; the page shows warnings in pt_BR by code (fallback the message).
- **L3** Template params never override common variables (spread params first, or drop reserved names).
- **L4** Scene input hash includes `pipeline.render.scene_*` settings (quality/bitrate) and the HyperFrames version from `/health` (cached; when
  unavailable, the render is blocked like an unhealthy renderer).
- **L5** «Renderizar» disabled for `approved`/`published` videos («Vídeo já aprovado»).
- **L6** `VideoProduction::start($revision, testMode: true)` refuses when the plan supports `pcm_44100` (pt_BR message, nothing created).
- **L9** `SceneCompositionWriter`: remove an incomplete target folder before the rename.
- **L11** `missingVisual` for a `labeled_diagram` scene of a video without a visual step: message ends «…: produza o vídeo de novo».
- Free-space check in the «Renderizar» modal: compare the estimate with `disk_free_space` of the media root; below it → warning (not a block).
- Not in scope: intermediates cleanup (owner decision, open question 5), X-Accel-Redirect (L10), L7 (note only).

## Tests (in addition to updating existing ones)
Real templates (each key in `config('services.renderer.templates_path')`/hyperframes, skipped if the folder is absent): planner variables ⊆
declared `data-composition-variables`, exactly one `data-duration` match, `_shared/scene.js`/`scene.css` copied. JS/PHP parity: a golden
fixture `tests/Fixtures/render/scene-timeline.json` (generate it once with `node` from `sceneTimeline()` — odd pauses, 0-ms pauses, trailing
1000; commit the JSON and the one-off script under `tests/Fixtures/render/`) compared with `ScenePlanner` timing. Tail. H1 (assembly
refuses changed hashes; redo blocked during render; stale final + `canUpload`; narration atomic write). M2 (queued past `max_wait` not
failed; deadline from `started_at`; no resubmit while running). M3 query count. M4 (two videos, same hash, two service ids). L1, L2, L3, L4,
L5, L6, L9. Media route: Range on `?download=1`; guest redirected/403. Horizon config: `supervisor-render` in `local` and `production`,
`maxProcesses` 1, queue `render`.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t14c`); `pint --test`; Larastan. Commit nothing. Report per item, real output,
deviations.
