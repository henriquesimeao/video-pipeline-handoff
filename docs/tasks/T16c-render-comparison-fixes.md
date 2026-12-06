# T16c — T16b review fixes (engine separation, comparable timings)

Same worktree `t16b` (uncommitted T16b changes are there), test DB `video_pipeline_testing_t16b`, same file limits as T16b.
Contract addition shared with T16a's fix task: `GET /health` also returns `remotion_bundle` (sha256 hex of the built bundle's content)
when Remotion is present.

- **M1** Engine pinned per run: scene and assembly runners take the engine from the submitted state (`$state['engine']`), never from the
  current `videos.renderer`; a cached state whose engine differs from the step's expected engine is dropped and the scene re-planned.
  «Tornar oficial» is refused while any `render`/`render_compare` step is not final (pending, running, or failed «fila indisponível»):
  «Termine ou refaça o render antes de trocar o renderizador.»
- **M2** Remotion hash = engine + `remotion` version + `remotion_bundle` (also in the final's `engine_version` meta, e.g.
  `4.0.x+<bundle[0:12]>`). Missing `remotion_bundle` → Remotion blocked like a missing version.
- **M3** Comparable timings: each final stores `rendered_scenes`, `reused_scenes`, `scenes_seconds_wall` (current definition) and
  `scenes_seconds_sum` (sum of `render_seconds` of the scene assets used, kept across reuse); the table shows both, plus «(reaproveitado)»
  when every scene was reused.
- **L1** Availability per engine: HyperFrames needs `hyperframes`, `ffmpeg`, `chromium`; Remotion needs `remotion`, `remotion_bundle`,
  `ffmpeg`, `chromium`. A broken Remotion never blocks HyperFrames. Use the service `problem` text when no version is missing.
- **L2** `finalIsStale(Asset)` works for any final (plans with the asset's `meta.engine`); stale comparison → «Comparação desatualizada»
  on the section and in the «Tornar oficial» modal (which then refuses).
- **L3** Render section shows the engine each scene/assembly step last ran with (from step state).
- **L4** «Tornar oficial» moves `producing` → `review` when the new official final is not stale.
- **L5** `wire:ignore` on the comparison wrapper.

Tests: the reviewer's list — golden HyperFrames scene hash equal to `main`; M1 refusal and forced engine flip mid-poll (no row of the other
engine deleted); reverse direction (Remotion official + HyperFrames comparison, swap back); fractional frames (127) duration within 1e-6;
`canUpload` unchanged by a comparison and after swap; cross-video reuse survives replacing a comparison; rows without `meta.engine` count as
HyperFrames; `/health` with Remotion missing keeps HyperFrames working; double «Tornar oficial» → already starting; escaped warning in the
table; timing fallback without `started_at`/`finished_at` (never negative); official «Renderizar» and audio/image/music redo refused while a
comparison runs.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report per item with real output.
