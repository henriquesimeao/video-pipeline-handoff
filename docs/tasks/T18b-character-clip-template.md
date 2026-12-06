# T18b — Renderer: `/probe` and the `character_clip` template (HyperFrames + Remotion)

Phase 4 (decisions 102, 104). **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: renderer, child processes, frame-exact video
handling in two engines). Worktree `t18b`, branched from **`t16a`** (Remotion engine, not on `main` yet — the orchestrator merges T16a
first and then main into this branch). **Runs in parallel with T18a/T18c**: touch only `renderer/**`, `docker/renderer/**`, `compose.yaml`
(renderer service). No PHP. Allowed: `docker compose build renderer`, `docker compose run --rm --no-deps renderer …`; every command under
~8 minutes.

## 1. `POST /probe`
Token required. Body `{path}` (relative to `MEDIA_ROOT`, confined, no symlinks, file must exist). Runs `ffprobe` (argument array, timeout
20 s) and answers 200 `{duration_ms, frames, fps, width, height, codec, pix_fmt, has_audio}`; frames by `nb_frames` or, when absent,
counted (`-count_frames`, capped by the timeout); 422 `invalid_media` when there is no video stream; 404 `not_found`. Synchronous, max
`PROBE_CONCURRENCY` (default 2) at once, 503 + Retry-After above.

## 2. Template `character_clip` (both engines, landscape 1920×1080)
Variables: common ones + `clip` (path under `media/`), `clip_frames` (int), `clip_fps` (number). The clip is shown muted, cover-fit, with
the common fades (to `fade_color`) and the `on_screen_text` lower third. Fitting to the scene's `frames` (= `duration_s × 30`):
- `rate = clip_duration / scene_duration`; when `0.8 ≤ rate` (clip at most 1.25× shorter) play it slowed (or sped up when longer: then
  show only the first `scene_duration` seconds at 1×, never speed up);
- when the clip is shorter than `scene_duration / 1.25`, play at 0.8× and hold the last frame with a slow zoom (Ken Burns, 1.00 → 1.04) for
  the rest.
- Frame-exact and deterministic: choose the implementation that each engine renders reliably — e.g. the service pre-renders the fitted clip
  with FFmpeg (`setpts`, `fps=30`, `tpad=stop_mode=clone`, scale/crop to 1920×1080, no audio) into the job's work folder before compositing,
  and the template plays that intermediate 1:1 (`<video>` in HyperFrames if its frame seeking is exact, `<OffthreadVideo>` in Remotion).
  Document the choice and why in the README. The pre-render is part of the scene job (same queue, timeouts, cleanup).
- Add `character_clip` to `TEMPLATE_KEYS`, the lint run, the static tests (variables declared, one `data-duration`, `textContent` only)
  and the Remotion parity/CSS generation of T16d.

## Tests
`/probe` (fields, no video → 422, confinement, symlink, concurrency 503), fitting maths (unit: slowdown, longer clip trimmed, short clip →
0.8× + hold), integration: each engine renders `character_clip` from a generated 4 s 25 fps clip into 6 s (slowdown) and 9 s (hold) scenes
→ exact frame count, 1920×1080, 30 fps, no audio, first/last frames sane (SSIM of the held frames vs the clip's last frame after zoom
compensation not needed: just non-black and changing zoom), and a mixed `/assemblies` with a `character_clip` scene. Lint clean.

Acceptance: build OK; `node --test` green 3 runs in a row; integration files green (in pieces). Do not commit. Report per section, real
output, render times per engine, and the exact `/probe` contract for T18a.
