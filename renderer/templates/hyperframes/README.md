# HyperFrames templates — contract (T11, T14a; for T14c)

One folder per `templates.key` (the neutral key of decision 7/34). The Laravel side validates `visual.params`
against the template's `params_schema` at import; this folder only renders.

```
renderer/templates/hyperframes/
  _shared/scene.css, scene.js   brand colours, fonts, fades, lower third, input cleaning (used by every template)
  image_motion/landscape/index.html     ai_image, stock, ai_video scenes (decisions 76, 77)
  timeline/landscape/index.html         template scene `timeline` (params year, label)
  labeled_diagram/landscape/index.html  template scene `labeled_diagram` (decision 89)
  narrator_card/landscape/index.html    character scenes until Phase 4 (decision 78)
```

Only `landscape/` (1920×1080, decision 67) exists today; `portrait/` (1080×1920) comes with the Shorts (Phase 5).

## Scene folder (what T14c builds for each scene)

```
<scene dir>/                       e.g. renders/<video_id>/scenes/<scene_id>/  (any folder under MEDIA_ROOT)
  index.html      copy of <key>/landscape/index.html with the root data-duration set to the scene length
  _shared/        copy of renderer/templates/hyperframes/_shared/
  media/…         the scene's files: image (Gemini JPEG), logo
  _vendor/        written by the service before each render (GSAP); never copy or create it
```

**`duration_s` → `data-duration`: T14c writes it into the copied `index.html`.** HyperFrames reads the root
`data-duration` from the static HTML before any script runs; a script that changes the attribute has no effect
(checked on 05/12/2026: static `2`, script sets `4` → the render is 2.000 s; static `6`, timeline of 4 s → 6.000 s).
So:

1. Each template has **exactly one** `data-duration` attribute, on the root, with the default `5`.
2. T14c replaces it: `data-duration="5"` → `data-duration="<seconds>"` (decimal point, at most 3 decimals, no
   exponent; scene length **including the pause after it**, the same value sent as `duration_s`). PHP equivalent of
   `setCompositionDuration()` in `renderer/lib/templates.mjs`: `preg_replace('/\bdata-duration="[^"]*"/', …)` after
   checking `preg_match_all` finds exactly 1.
3. `duration_s` in `variables` must be the same number: the GSAP timeline uses it (fades, motion, end of timeline).

The render is then exactly `duration_s` long (4.000 s, 120 frames at 30 fps in the tests).

`POST /renders {id, composition_dir: "<scene dir>", output, quality: "high", video_bitrate, variables}`
— `quality: "high"` (H.264 High) and a high `video_bitrate` (e.g. `20M`) for the intermediate; the delivery encode
of decision 75 happens in `/assemblies`. `RENDER_WORKERS` stays 1 (decision 86).

## Variables

Values arrive as JSON (`variables` of `/renders` and `/snapshots`). Templates clean every value
(`_shared/scene.js`): text has control characters removed, whitespace collapsed and is cut (with `…`) at the limit
in graphemes; colours must be `#rrggbb`; fonts only letters, digits, spaces, `-`, `_`; media paths must be relative
under `media/` (`media/x.jpg`, no `..`, no URL); invalid values fall back to the default. Text is set with
`textContent` only. A missing optional value hides its element.

### Common (every template)

| Variable | Type | Default | Notes |
|---|---|---|---|
| `duration_s` | number | `5` | scene length incl. the pause after it; must equal the root `data-duration` |
| `fade_in_ms` | number | `300` | `0` for the first scene; fade from black (decision 90) |
| `fade_out_ms` | number | `300` | fade to black, ending on the last frame (duration − 1/30 s) |
| `color_primary` | `#rrggbb` | `#1e40af` | accents (bars, chip, lower-third stripe, glow) |
| `color_background` | `#rrggbb` | `#0f172a` | background, lower-third panel |
| `color_text` | `#rrggbb` | `#f8fafc` | |
| `font_heading`, `font_body` | string | `Inter` | font family installed in the image; falls back to Inter, Noto Sans |
| `logo` | `media/…` | `""` | corner logo top right (big logo in `narrator_card`) |
| `section` | string ≤ 80 | `""` | kicker in `timeline`/`labeled_diagram`, subtitle in `narrator_card`; not shown in `image_motion` |
| `on_screen_text` | string ≤ 120 | `""` | animated lower third, bottom left inside the 5 % safe area, at most 2 lines |

When both fades do not fit in `duration_s`, they are scaled down to fit.

### Per template

| Template | Variable | Type | Default | Source in T14c |
|---|---|---|---|---|
| `image_motion` | `image` | `media/…` | `""` | the scene's Gemini image (JPEG) |
| | `motion` | `zoom_in` \| `zoom_out` \| `pan_left` \| `pan_right` | `zoom_in` | T14c's choice (e.g. alternate per scene) |
| `timeline` | `year` | string ≤ 20 | `""` | `visual.params.year` |
| | `label` | string ≤ 120 | `""` | `visual.params.label` |
| `labeled_diagram` | `image` | `media/…` | `""` | the scene's Gemini illustration (decision 89) |
| | `title` | string ≤ 80 | `""` | humanised `visual.params.diagram` (`safety_brake` → `Safety brake`) |
| | `highlight_label` | string ≤ 40 | `""` | humanised `visual.params.highlight` |
| `narrator_card` | `channel_name` | string ≤ 60 | `""` | `channels.name` |

## Rules for templates

1. **Self-contained, no network.** Every file a template uses lives in the scene folder. No CDN, no web fonts from
   URLs, no `fetch`/XHR. Fonts in the image: Inter (`fonts-inter`, OFL), Noto (incl. CJK and emoji), Liberation,
   DejaVu, FreeFont.
2. **GSAP** comes from `<script src="_vendor/gsap.min.js"></script>`, written by the service (GSAP 3.15.0 vendored by
   the pinned `hyperframes` package) before every render and snapshot. Do not commit a `_vendor/` folder.
3. **Composition structure** (HyperFrames 0.10.15, `hyperframes lint` 0 errors / 0 warnings):
   - root `<div id="root" data-composition-id="<key>" data-width="1920" data-height="1080" data-duration="5">`;
   - a scene is one shot, so its layers are **static** children (no `data-start`): lint allows at most 3 timed
     elements per file and warns about nested structure inside timed ones, while static layers may nest freely and
     are visible for the whole composition. The GSAP timeline does all the timing;
   - no `<img>` is timed: in the tests an `<img>` with `data-start` and no `data-duration` was hidden from 3 s on
     (4 s composition). Two empty `<img>` tags count as a duplicate for lint, so the corner logo starts with a
     transparent 1×1 `data:` GIF and scripts set the real `src`. An `<img>` whose `src` is set by a script showed in
     both the render and the snapshot;
   - one paused timeline, absolute positions, registered in the composition file itself:
     `window.__timelines['<key>'] = tl;` (lint looks for it there). It ends exactly at `duration_s`
     (`SceneKit.finish`). No `requestAnimationFrame`, timers, `Date.now()` or random values.
4. **Variables** are declared on `<html data-composition-variables='[…]'>` and read only through
   `window.__hyperframes.getVariables()`.

## How the service is called (T14c, T15)

All paths are relative to `MEDIA_ROOT` (`storage/app/private` on the `media` volume).

- `POST /renders {id, composition_dir, composition?, output, fps?, quality?, workers?, video_bitrate?, variables?}`
  → 202 (200 with the current status when the id is known); poll `GET /renders/{id}`. `variables` are passed to
  `hyperframes render --variables-file`. `workers` defaults to 1 (decision 86); more than 1 is refused (422
  `workers_not_allowed`) unless the composition root has a `data-duration` of at most 120 s.
- `POST /snapshots {composition_dir, at: [seconds…], output_dir, variables?}` → PNG paths (`<output_dir>/at-<s>s.png`).
  The snapshot CLI has no `--variables`, so the service mirrors the folder (hard links) into `renders/.staging/<uuid>/`,
  injects `window.__hfVariables` at the top of `index.html`, and removes the copy after. Snapshots always open
  `index.html`. At most `SNAPSHOT_CONCURRENCY` (default 1) run at once; more get 503 with `Retry-After`. Closing the
  connection cancels the snapshot.
- `POST /assemblies` → see below.

Renders and assemblies share one id space, one FIFO and `RENDER_CONCURRENCY`. Submitting an id that belongs to the
other kind is 409 `id_conflict`; `GET` of the other kind's endpoint is 404. Statuses carry `kind`
(`render` | `assembly`).

Refused by the service (422): a composition folder that contains a symlink anywhere; any path segment starting with
`-`; any path under `renders/.service/` or `renders/.staging/` (the service's own state: `renders/.service/<id>/` holds
the job's `status.json`, `variables.json` and the `work/` folder); variables with a `__proto__`, `constructor` or
`prototype` key at any depth. Before every render, assembly and snapshot the service checks that `MEDIA_ROOT` and the
temp dir have at least `RENDER_MIN_FREE_GB` (default 10) free: a job fails with that reason, a snapshot answers 507.

## `POST /assemblies` — final mix and delivery encode (decisions 68, 75, 90)

Request (JSON, header `X-Renderer-Token`; unknown fields → 422 `unknown_field`):

| Field | Type | Default | Rule |
|---|---|---|---|
| `id` | string | — | `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`; idempotent |
| `scenes` | list of paths | — | 1–2000 `.mp4`, in order; all the same width, height, frame rate and codec |
| `narration` | path | — | `.wav .mp3 .m4a .aac .flac .ogg .opus`, any rate, mono or stereo |
| `music` | path | none | same extensions; omitted = no music (decision 83) |
| `output` | path | — | `.mp4`, not one of the inputs |
| `fps` | int | `30` | 1–120 |
| `video_bitrate` | string | `"8M"` | `8M`, `8000k` or bits; 100k–100M; maxrate ×1.25, bufsize ×2 |
| `gop` | int | `15` | 1–600; closed GOP, `-sc_threshold 0` |
| `loudness` | object | `{integrated: -14, true_peak: -1, lra: 11}` | integrated −70…−5, true_peak −9…0, lra 1…50; keys optional |
| `music_gain_db` | number | `-6` | −60…12 |
| `duck` | object | `{reduction_db: 18, attack_ms: 20, release_ms: 400}` | 0…40, 0.01…2000, 0.01…9000; `reduction_db: 0` = no ducking |
| `music_crossfade_ms` | int | `2000` | 0…30000; at most half the music length is used |
| `music_fade_out_ms` | int | `3000` | 0…60000 |

Paths: relative to `MEDIA_ROOT`, no `..`, no segment starting with `-`, no control characters, not under
`renders/.service` or `renders/.staging`, no symlink leading outside (422 `invalid_path` / `path_escape`); inputs must
exist (422 `not_found`). Every scene is probed with ffprobe at submit and again when the job starts: a scene without a
readable video stream is 422 `invalid_media`, a scene that differs from the first is 422 `scene_mismatch`.

Answers: 202 with the status (new id), 200 with the current status (known id), 409 `id_conflict`, 401, 413, 422.

`GET /assemblies/{id}` → 200:

```json
{
  "id": "video-123-final", "kind": "assembly", "status": "queued|running|done|failed",
  "progress": 0.42, "output": "renders/video-123/final.mp4", "duration_ms": 1803000, "size_bytes": 1812345678,
  "loudness": {"integrated": -14.0, "true_peak": -1.5, "lra": 6.2},
  "video": {"codec": "h264", "profile": "High", "width": 1920, "height": 1080, "fps": 30, "gop": 15},
  "error": null, "log_tail": ["[video] …", "[mux] …"],
  "created_at": "…", "started_at": "…", "finished_at": "…"
}
```

`loudness` and `video` are measured on the delivered file (ffmpeg `ebur128=peak=true`, ffprobe) and are null until
`done`. `progress` comes from FFmpeg `-progress` (weights: video 70 %, audio passes 25 %, final check 5 %).
`log_tail` keeps the last 50 FFmpeg lines (progress lines excluded), each prefixed with its step. A job running when
the service stops or restarts ends `failed` with `error` starting `interrompido`. `output` is written only when the
job succeeds (temporary file in `renders/.service/<id>/work/`, then renamed).

Pipeline, one FFmpeg/ffprobe process per step (argument arrays, no shell), work files in
`renders/.service/<id>/work/`, each step limited by what is left of `RENDER_TIMEOUT_S`:

1. ffprobe of every scene (same width/height/frame rate/codec).
2. Video: concat demuxer over a list the service writes (absolute paths, `-safe 0`) → libx264 `medium`, High,
   yuv420p, CFR `fps`, `video_bitrate` (maxrate ×1.25, bufsize ×2), `-g gop -keyint_min gop -sc_threshold 0
   -flags +cgop -bf 2`, faststart. (x264 caps `keyint_min` at `gop/2+1`; with `scenecut=0` no extra key frames.)
3. Loudness of the narration alone: sets the ducking key level (key normalised to −20 LUFS, compressor ratio 20,
   threshold so speech is reduced by ≈ `reduction_db`).
4. Loudness of the full mix (loudnorm pass 1). The mix: narration → 48 kHz stereo, padded/trimmed to the video;
   music → 48 kHz stereo, looped by opening it once per copy with `acrossfade` at each loop point, trimmed, faded out,
   at `music_gain_db`, `sidechaincompress` keyed by the narration; `amix` without normalisation.
5. Same mix with loudnorm pass 2 (`linear=true`, measured values; falls back to one pass when the measure is not
   finite, e.g. silence), AAC-LC 48 kHz stereo 384 kbps, muxed with the copied video, cut to the video length,
   faststart. The loudnorm true-peak target is `true_peak − 0.5 dB`, the head-room AAC needs.
6. EBU R128 measure (`ebur128=peak=true`) and ffprobe of that file, then the rename into `output`.

Music shorter than 1 s, or needing more than 1000 loops, fails the job.

## Rendering notes (measured on the arm64 Mac, 05/12/2026)

- With `workers = 1` HyperFrames streams frames straight into FFmpeg; with 2 or more it writes them to disk first
  (~25 GB/min at 1080p), which is why the service allows it only for compositions of at most 120 s (decision 86).
- `quality: draft` encodes H.264 Constrained Baseline; `delivery`/`high` encode H.264 High.
- A 4 s scene template renders in 7.1–8.3 s at `quality: high` (about 2 s per second of video, 1 worker):
  plan ~1 h of scene renders for a 30-min video before the assembly.
- The assembly of the 6 s test video takes about 1 s; its video step is the bulk (libx264 `medium`).
- HyperFrames passes `--disable-dev-shm-usage` to Chrome, so the container's small `/dev/shm` is not a problem.

## Dev tools (renderer image)

- `node bin/lint-templates.mjs [key…]` — lint every template folder and a staged scene of each.
- `node bin/preview-template.mjs <key> [--at=1.5] [--duration=4] [--vars=<json>] > still.png` — a still on stdout
  (sample media generated with FFmpeg); `--render [--frame=<s>]` renders the scene and prints time and ffprobe.
