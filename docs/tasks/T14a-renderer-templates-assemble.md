# T14a — HyperFrames scene templates and the `/assemblies` endpoint

Phase 3. Worktree `t14a` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14a`). Read decisions 67, 68, 70, 74, 75, 78,
86, 89, 90, 92 and `renderer/templates/hyperframes/README.md` (the template contract from T11). Touch only `docker/renderer/**`,
`renderer/**`, `compose.yaml` (renderer service only). **No PHP in this task** (T14c does the Laravel side). Node: built-ins and the
pinned `hyperframes` only. You may run `docker compose build renderer` and `docker compose run --rm --no-deps renderer <cmd>`.

## 1. Image
- Add the Debian package `fonts-inter` to the renderer image (Inter, OFL). Templates use `font-family: Inter, "Noto Sans", sans-serif`.

## 2. Scene templates (landscape 1920×1080 only; portrait comes in Phase 5)

Folder per key under `renderer/templates/hyperframes/`: `image_motion`, `timeline`, `labeled_diagram`, `narrator_card`, plus
`_shared/` (CSS + small JS used by all: brand colours, fonts, fade in/out, the `on_screen_text` lower third). Each template's
`landscape/index.html` is a complete HyperFrames composition that **T14c copies** into a scene folder together with `_shared/`
(as `_shared/`) and the scene media (as `media/…`). Lint clean (0 errors, 0 warnings).

Common variables (every template; defaults declared):
- `duration_s` (number, scene length including the pause after it), `fade_in_ms` / `fade_out_ms` (default 300; 0 for the first
  scene's fade in), `color_primary`, `color_background`, `color_text` (defaults `#1e40af`, `#0f172a`, `#f8fafc`),
  `font_heading`, `font_body` (default `Inter`), `logo` (path under `media/`, optional), `section` (string, optional),
  `on_screen_text` (string ≤ 120, optional → animated lower third, readable, safe-area 5 %).
- The root `data-duration` must equal `duration_s`. Since `data-duration` is static HTML, set it from the variable **before** the
  timeline is built if HyperFrames allows; if it does not, T14c will write the value into the copied `index.html` — find out which
  and document it in the README (it decides how T14c works).

Per template:
- `image_motion` (ai_image, stock, ai_video scenes — decisions 76, 77): `image` (path under `media/`), `motion`
  (`zoom_in|zoom_out|pan_left|pan_right`, default `zoom_in`), slow Ken Burns over the whole scene, cover-fit, no letterbox.
- `timeline` (params `year`, `label` — the seeded `params_schema`): big year + label, brand colours, simple timeline bar animation.
- `labeled_diagram` (decision 89; params `diagram`, `highlight`): `image` (AI technical illustration under `media/`), `title`
  (T14c sends the humanised `diagram`, e.g. "Safety brake"), `highlight_label` (humanised `highlight`); image on one side, title
  and a highlight chip on the other, gentle zoom on the image.
- `narrator_card` (decision 78; `character` scenes until Phase 4): channel name (`channel_name`), logo, `section`, brand colours.

All text through `textContent`. Deterministic motion only (GSAP timeline, absolute positions).

## 3. `POST /assemblies` (async, like `/renders`)

Body: `{id, scenes: [path…] (≥1, ordered), narration: path, music?: path, output: path, fps?: 30, video_bitrate?: "8M",
gop?: 15, loudness?: {integrated: -14, true_peak: -1, lra: 11}, music_gain_db?: -6, duck?: {reduction_db: 18, attack_ms: 20,
release_ms: 400}, music_crossfade_ms?: 2000, music_fade_out_ms?: 3000}`. Same rules as `/renders`: token, paths relative to
`MEDIA_ROOT` and confined, ids idempotent, FIFO with `RENDER_CONCURRENCY`, status persisted in `renders/.service/<id>/`, disk check,
`spawn` with argument arrays only, timeouts, process-group kill, stderr tail. `GET /assemblies/{id}` → status with `progress`
(from FFmpeg `-progress`), and when done `{output, duration_ms, size_bytes, loudness: {integrated, true_peak, lra} measured on the
output, video: {codec, profile, width, height, fps, gop}}`.

Pipeline (FFmpeg in the image; one process per step; work files under `renders/.service/<id>/work/`):
1. `ffprobe` every scene: same width/height/fps, else 422 at submit (checked when the job starts too).
2. Video: concat demuxer (list file written by the service, `-safe 0` with absolute paths it built itself) → re-encode H.264 High,
   `yuv420p`, `-r fps`, target `video_bitrate` (maxrate ×1.25, bufsize ×2), closed GOP of `gop` frames (`-g`, `-keyint_min`,
   `-sc_threshold 0`, `-flags +cgop`), `-movflags +faststart` (decision 75).
3. Audio: narration (any rate, mono) resampled to 48 kHz stereo. Music (optional): looped to the video length with a crossfade of
   `music_crossfade_ms` at each loop point, faded out at the end, at `music_gain_db`, ducked under the narration with
   `sidechaincompress` keyed by the narration (≈ `reduction_db` under speech, back in the pauses — decision 68). Mix.
4. Loudness: `loudnorm` two passes (measure, then `linear=true` with the measured values) to `integrated`/`true_peak`/`lra`.
5. Mux video + AAC-LC 48 kHz stereo 384 kbps; output length = video length (audio padded/trimmed). Write to a temp name, then
   rename into `output`. Measure the final loudness (`ebur128` or a loudnorm analysis pass) and report it.

## Tests (`node --test`, plus `RENDERER_INTEGRATION=1` for the real ones)
Unit: body validation (paths, ranges, ≥1 scene), FFmpeg argument/filter-graph building (no shell; snapshot of the arrays),
progress parsing, status persistence and restart (running → failed «interrompido»). Integration (real FFmpeg/Chrome, tiny fixtures
generated in the test: 3 × 2 s colour clips, a 6 s sine "narration" with gaps, a 4 s "music"): output plays, duration = sum of
scenes (±1 frame), keyframe every 15 frames and closed GOP, `moov` before `mdat`, integrated loudness −14 ± 1 LU and true peak
≤ −1 dBTP, music louder in the gaps than under the narration. Templates: `hyperframes lint` on every template; a snapshot of each
with sample variables (PNG non-empty, differs when `on_screen_text` changes); a real 4 s render of each template.

## Acceptance
`docker compose build renderer`; `node --test` green 10 runs in a row; integration tests green; paste the ffprobe/loudness output of the
integration assembly and the render time of each template render. Do not commit. Report: the template variables (final list per
key), how `duration_s` reaches `data-duration`, and the exact `/assemblies` contract for T14c.
