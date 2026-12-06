# T16b — Remotion adapter and side-by-side comparison in Laravel

Phase 3 (decisions 7, 70, 102). Worktree `t16b` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t16b`). **Runs in parallel
with T16a** (renderer side): do not touch `renderer/**`, `docker/**`, `compose.yaml`. Use the Remotion request contract **as written in
`docs/tasks/T16a-remotion-engine.md` §3** (fake it with `Http::fake`). Read decisions 67, 68, 75, 86, 92, 97, 101, 102 and
`app/Domain/Render/**` (planner, writer, runners, `RenderSteps`, `RenderProduction`, `HyperFramesRenderer`, `RendererHealthCheck`).
`app/**`, `config/**`, `database/migrations/**` (one migration), `resources/**`, `tests/**` may change. No packages.

## 1. Engine-aware rendering
- `RemotionRenderer` implements `Renderer` with `RendererClient` (`renderScene` sends the T16a body: `engine`, `template` = scene key,
  `composition_dir`, `output`, `fps`, `frames`, `variables`; status/assembly identical). Resolve the adapter by engine
  (`Renderer::HyperFrames|Remotion` enum already on videos/channels) through one factory.
- `ScenePlanner`: variables and frames identical for both engines. Input hash adds the engine and its version from `/health`
  (`hyperframes` or `remotion`); for Remotion the template-folder hash is replaced by the engine version (the bundle is in the image).
- `SceneCompositionWriter`: for Remotion writes only `media/…` (same media copies and checksums) under
  `renders/<video_id>/scenes/<scene_id>/<input_hash>/composition/`.
- Remove «Remotion chega na T16»: «Renderizar» works for Remotion videos (blocked when `/health` has no `remotion`, pt_BR message).
- Scene and final assets store `meta.engine`. Reuse by hash naturally separates engines.

## 2. Comparison
- Migration: add `render_compare` to the `pipeline_steps.step` enum and the PHP enum (the orchestrator updates `docs/data-model.md`).
- Action «Renderizar também com {outro motor}» (video page; same enable rules as «Renderizar» plus: the official final exists; confirmation
  with scenes to render vs reused and estimated time). Creates/resets `render_compare` steps (one per scene + one assembly) that run the
  same jobs with the other engine; the comparison final is an asset `render` with `meta.kind = comparison`, `meta.engine`, same meta as a
  final. It never changes the video status, never replaces the official final, never counts for `canUpload()`; a new comparison replaces
  the previous comparison (files removed after the new one commits). `stuckSteps()/requeueStuck()` include `render_compare`.
- Timing facts on both finals: `meta.render_seconds` = (last scene step `finished_at` − first scene step `started_at`) and
  `meta.assembly_seconds`; per-scene seconds kept in the scene asset meta (`render_seconds`) — measured from the service status
  (`started_at` → done) when available.
- Video page «Comparação de renderizadores» (only when a comparison final exists): two `<video controls>` side by side (official left,
  labelled with the engine), a table (engine, render time scenes/assembly, total, size, bitrate, duration, loudness I/TP/LRA, warnings) and
  «Quadros de amostra»: buttons for 4 instants (10 %, 35 %, 60 %, 85 % of the duration) that seek both players to that instant, plus
  «Sincronizar» (play/pause/seek of one drives the other) — a small inline JS snippet on the two `<video>` elements, no server-side frame
  extraction.
- «Tornar oficial»: switches `videos.renderer` to the comparison engine and swaps the two finals' `kind` (comparison ↔ final) in one
  transaction (stale rules of T14f apply to the new official final).

## Tests
Remotion request body (fake), engine in hash (different hashes, no cross-engine reuse), writer output for Remotion (media only), «Renderizar»
for Remotion (enabled/blocked by health), comparison steps and jobs (other engine, reuse, assembly once, status unchanged, official final
kept, previous comparison replaced, files removed), timing meta, page rendering (both players, table, sample-instant buttons; guest denied
on media), «Tornar oficial» swap, stuck/requeue for `render_compare`. Existing render tests stay green.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t16b`); `pint --test`; Larastan. Do not commit. Report per section, real
output, deviations, and what the orchestrator must run (migration, Horizon restart, renderer rebuild from T16a).
