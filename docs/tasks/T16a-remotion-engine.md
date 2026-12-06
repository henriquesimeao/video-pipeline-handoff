# T16a — Remotion as a second engine in the renderer service

Phase 3 (decisions 7, 70, 102). Worktree `t16a` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t16a`). **Runs in parallel
with T16b** (Laravel side): touch only `renderer/**`, `docker/renderer/**`, `compose.yaml` (renderer service only). No PHP. Read
`renderer/templates/hyperframes/README.md` (contract: variables, cuts/fades, frames), the 4 scene templates + `_shared/`, `renderer/lib/**`
(`args.mjs`, `queue.mjs`, `hyperframes.mjs`, `app.mjs`) and the official Remotion docs (Docker, `@remotion/bundler`, `@remotion/renderer`
`renderMedia`/`selectComposition`, licence). You may run `docker compose build renderer` and `docker compose run --rm --no-deps renderer …`.

## 1. Image and versions
- Add `remotion`, `@remotion/bundler`, `@remotion/renderer`, `react`, `react-dom` (+ TypeScript only if the bundler needs it) **pinned to
  exact versions** in `renderer/package.json` + lockfile (`npm ci`). Pick the latest stable `4.0.x` at build time; record it in the README.
- Remotion must use the browser already in the image if supported (`browserExecutable`); otherwise its own headless shell, downloaded at
  **build** time, never at runtime. Same for the compositor binary (linux-arm64 and linux-x64). Rendering works offline.
- The Remotion project (`renderer/remotion/`) is bundled **at image build** into `/srv/renderer/remotion-bundle`; the service never bundles
  at runtime. `/health` adds `remotion` (version) and is `ok` only when the bundle exists.

## 2. Compositions (`renderer/remotion/src/`)
One composition per scene key — `image_motion`, `timeline`, `labeled_diagram`, `narrator_card` — 1920×1080, 30 fps, visually matching the
HyperFrames templates (same layout, colours, fonts — Inter from the image —, motions, fades, lower third). Same variables, same names and
defaults as the HTML templates (common + per template; see the README). Shared components for fades (to `fade_color`), the lower third and
the brand. `durationInFrames` = `frames` from the request (via `calculateMetadata`/input props). Deterministic: animation only from
`useCurrentFrame()`; no `Math.random`, no timers, no network. Text only as React text nodes (never `dangerouslySetInnerHTML`). Media paths
in variables are relative to `media/` exactly as in HyperFrames; the service makes the job's `media/` reachable to the browser without
copying it into the bundle (e.g. per-job static serving on 127.0.0.1 from the confined composition folder) — never outside `MEDIA_ROOT`.

## 3. Contract
`POST /renders` gains `engine` (`"hyperframes"` default, `"remotion"`). For `remotion` the body is:
`{id, engine: "remotion", template: <key>, composition_dir, output, fps: 30, frames: <int ≥ 1>, quality?, video_bitrate?, variables}`
- `composition_dir` (relative, confined, no symlinks) contains only `media/…`; `composition` is not used; `template` must be one of the 4
  keys (422 `unknown_template`); `frames` required for remotion (422 `invalid_value`); `variables.duration_s` must equal `frames/fps`
  within 1 µs (422 `duration_mismatch`).
- Output: H.264 (`yuv420p`), `fps`, exactly `frames` frames, `video_bitrate` default `20M` (same as the HyperFrames scene intermediate),
  no audio track, written to a temp name then renamed. Same queue (FIFO, `RENDER_CONCURRENCY`), ids (idempotent; same id with another
  engine → 409), status shape, `progress` (from `onProgress`), `started_at`, timeouts, cancellation on shutdown, `error_code`,
  log tail, status persistence and restart (`interrupted`). Ids of the two engines share one id space.
- Existing HyperFrames requests unchanged (no `engine` → hyperframes). README documents the remotion body and errors.

## Tests (`node --test`, plus `RENDERER_INTEGRATION=1`)
Unit: body validation for both engines (engine, template, frames, duration mismatch, paths), remotion job argument building (no shell),
progress mapping, idempotency/409 across engines, restart → interrupted. Integration (real): render each of the 4 templates with sample
variables and a test image — exact frame count (`ffprobe -count_frames`), 1920×1080, 30 fps, H.264, no audio; a 2-scene `/assemblies` run
with one HyperFrames scene and one Remotion scene succeeds (contract compatible); render time per template for 4 s and for 30 s; one PNG
frame per template at 50 % next to the HyperFrames one (saved under the test temp dir and described in the report).

Acceptance: `docker compose build renderer`; `node --test` green 5 runs in a row; integration green; HyperFrames tests unchanged and green.
Do not commit. Report: pinned versions, image size before/after, render times (both engines, same templates and lengths), the exact
remotion request contract, and visual differences you saw.
