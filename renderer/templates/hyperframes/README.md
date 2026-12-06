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
  character_clip/landscape/index.html   character scenes with a clip of the character bank (Phase 4, decision 104; see below)
  lottie/landscape/index.html, lottie-fit.js, lottie-guard.js   template scene `lottie` (decision 107; HyperFrames only; see below)
  generated_animation/landscape/guard.js, README.md   pages written by Claude (decision 110, T24b; HyperFrames only; no index.html here — contract in that README)
  thumbnail/landscape/index.html        YouTube thumbnail 1280×720, snapshots only (T15, decision 99; see below)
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

**`data-duration`: T14c writes it into the copied `index.html`.** HyperFrames reads the root `data-duration` from
the static HTML before any script runs; a script that changes the attribute has no effect (checked on 05/12/2026:
static `2`, script sets `4` → the render is 2.000 s; static `6`, timeline of 4 s → 6.000 s). So:

1. Each template has **exactly one** `data-duration` attribute, on the root, with the default `5`.
2. T14c replaces it: `data-duration="5"` → `data-duration="<n / fps>"` (decimal point, **6 decimals**, trailing
   zeros dropped, no exponent; see "Frames" below). PHP equivalent of `setCompositionDuration()` /
   `framesToSeconds()` in `renderer/lib/templates.mjs`: `preg_replace('/\bdata-duration="[^"]*"/', …)` after
   checking `preg_match_all` finds exactly 1; the value is `rtrim(rtrim(number_format($n / $fps, 6, '.', ''), '0'), '.')`.
3. **The templates read the scene length from the root `data-duration`** (T14e L8), not from `duration_s`.
   `duration_s` is only a fallback for a root without a valid `data-duration`; T14c may still send it (same value).

### Frames (T14e H1, measured on the arm64 Mac, 05/12/2026)

HyperFrames renders `ceil(data-duration × fps)` frames, with a small tolerance for float error:

| `data-duration` | × 30 | frames rendered | MP4 duration |
|---|---|---|---|
| `4.2` | 126 | 126 | 4.200000 s |
| `4.201` | 126.03 | 127 | 4.233333 s |
| `4.21` | 126.3 | **127** | 4.233333 s |
| `4.233` (127/30, 3 decimals) | 126.99 | 127 | 4.233333 s |
| `4.233333` (127/30, 6 decimals) | 126.99999 | **127** | 4.233333 s |
| `1.666666` (50/30, truncated) | 49.99998 | 50 | 1.666667 s |
| `1.666667` (50/30, 6 decimals) | 50.00001 | **50** | 1.666667 s |
| `1.6668` | 50.004 | 51 | 1.700000 s |
| `1.667` | 50.01 | 51 | 1.700000 s |

So a length that is not a whole number of frames is rounded **up** (4.21 s → 127 frames, 4.233 s), and every
scene would add up to one frame of drift. `n / fps` written with 6 decimals is always exactly `n` frames (the
error is below 2·10⁻⁵ frames at 30 fps; HyperFrames tolerates at least 10⁻⁵ and at most 4·10⁻³ frames: 50.00001
→ 50, 50.004 → 51). The tests `renders fractional lengths to the frame` (templates integration) render these cases.

**Rule for T14c:** work in cumulative cut times, not per-scene lengths.

1. Cut times (ms from the start of the video) `cut_0 = 0 < cut_1 < … < cut_N` — see "Cuts and fades" below.
2. `F_i = round(cut_i × fps / 1000)` (PHP `round()` and JS `Math.round()` agree for positive values).
3. Scene `i` has `n_i = F_{i+1} − F_i` frames; its `data-duration` is `n_i / fps` with 6 decimals.
4. Send `/assemblies` the frames of every scene (`{path, frames: n_i}`); the video is `F_N` frames,
   `F_N / fps` seconds. Rounding never accumulates: the sum of the `n_i` is `F_N` by construction.

`renderer/lib/scene-timing.mjs` (`sceneTimeline()`) is the reference implementation, with unit tests; the
50-scene integration test assembles a video built that way and checks that every scene boundary lands on its frame.

### Cuts and fades (T14e M4, decisions 55, 90)

The narration is the scene audios joined with the pause rule of T09 §1 (`p_i` = pause before scene `i`, 300 ms,
700 ms at a section change). Each cut sits **in the middle of a pause**:

- scene `i` covers `[start_i − p_i/2, end_i + p_{i+1}/2]` of the narration timeline;
- the first scene starts at 0; the last ends at the narration end plus its trailing pause, if any (the assembly pads
  the narration with silence up to the video length and reports `padded_ms`);
- `fade_in_ms` of scene `i` ≤ `p_i / 2` (0 for the first scene), `fade_out_ms` ≤ `p_{i+1} / 2` (the last scene:
  ≤ the trailing pause, 0 without one): **150 ms** for 300 ms pauses, **350 ms** for 700 ms pauses. Fades then
  happen while nobody speaks. The cut is snapped to a frame, so a fade may reach at most half a frame (≈ 17 ms)
  into the speech;
- the fade colour is `fade_color`, by default `color_background` (no dip to black).

`renders/<video>/scenes/<scene_id>/` is rendered with `POST /renders {id, composition_dir: "<scene dir>", output,
quality: "high", video_bitrate, variables}` — `quality: "high"` (H.264 High) and a high `video_bitrate` (e.g.
`20M`) for the intermediate; the delivery encode of decision 75 happens in `/assemblies`. `RENDER_WORKERS` stays 1
(decision 86).

## Variables

Values arrive as JSON (`variables` of `/renders` and `/snapshots`). Templates clean every value
(`_shared/scene.js`): text has control characters removed, whitespace collapsed and is cut (with `…`) at the limit
in graphemes; colours must be `#rrggbb`; fonts only letters, digits, spaces, `-`, `_`; media paths must be relative
under `media/` (`media/x.jpg`, no `..`, no URL); invalid values fall back to the default. Text is set with
`textContent` only. A missing optional value hides its element.

### Common (every template)

| Variable | Type | Default | Notes |
|---|---|---|---|
| `duration_s` | number | `5` | fallback scene length, used only when the root has no valid `data-duration` (L8) |
| `fade_in_ms` | number | `300` | `0` for the first scene; ≤ half the pause before the scene (see "Cuts and fades") |
| `fade_out_ms` | number | `300` | ≤ half the pause after the scene; ends on the last frame (length − 1/fps, fps from the root `data-fps`, default 30) |
| `fade_color` | `#rrggbb` | `""` | colour of both fades; empty or invalid = `color_background` (decision 90) |
| `color_primary` | `#rrggbb` | `#1e40af` | accents (bars, chip, lower-third stripe, glow) |
| `color_background` | `#rrggbb` | `#0f172a` | background, lower-third panel |
| `color_text` | `#rrggbb` | `#f8fafc` | |
| `font_heading`, `font_body` | string | `Inter` | font family installed in the image; falls back to Inter, Noto Sans |
| `logo` | `media/…` | `""` | corner logo top right (big logo in `narrator_card`) |
| `section` | string ≤ 80 | `""` | kicker in `timeline`/`labeled_diagram`, subtitle in `narrator_card`; not shown in `image_motion` |
| `on_screen_text` | string ≤ 120 | `""` | animated lower third, bottom left inside the 5 % safe area, at most 2 lines |

When both fades do not fit in the scene length, they are scaled down to fit.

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
| `character_clip` | `clip` | `media/…` | `""` | the bank clip, copied as `media/clip.<ext>` (T18a); mp4, mov, mkv or webm |
| | `clip_frames` | JSON integer | `0` | `frames` of `POST /probe` for that file (a string such as `"100"` is 422 `invalid_value`) |
| | `clip_fps` | JSON number | `0` | `fps` of `POST /probe` for that file (`25`, `29.97`; not a string) |
| `lottie` | `animation` | `media/….json` \| `media/….lottie` | `""` | the animation row's file, copied as `media/animation.<json\|lottie>` (T22a) |
| | `animation_frames` | JSON integer | `0` | `op − ip` of the animation (1–36 000; a string is 422 `invalid_value`) |
| | `animation_fps` | JSON number | `0` | `fr` of the animation (0 < fps ≤ **240**: a cap kept on purpose; T22a enforces the same cap when an animation is uploaded, so a file that passes there never gets a 422 here) |
| | `loopable` | JSON boolean | `false` | the animation row's `loopable` |
| | `layout` | `full` \| `right` | `full` | `visual.params.layout` |

Paths in a request (`composition_dir`, `output`, `POST /probe` `path`) are relative to `MEDIA_ROOT`, the root of the
Laravel `local` disk: Laravel sends the `path` column of its own tables unchanged.

## `character_clip` (T18b, decisions 102, 104)

A clip of the character bank (`character_clips`), shown **muted**, cover-fit, with the common fades (to `fade_color`),
the corner logo and the `on_screen_text` lower third; `section` is not shown. Same variables, layout and motion in
both engines (`remotion/src/templates/CharacterClip.jsx`). T18a writes the scene folder like any other (HyperFrames:
this `index.html` + `_shared/` + `media/clip.<ext>`; Remotion: `media/` only) and sends `clip`, `clip_frames`,
`clip_fps` with the common variables.

**Fitting** (`remotion/src/clip-fit.js` `clipFit()`; the HTML page has the same function inline and
`tests/remotion-parity.test.mjs` keeps them equal). `rate = clip length / scene length`, clip length =
`clip_frames / clip_fps`, scene length = the scene's frames / fps:

| Case | Playback | Example (4 s clip at 25 fps) |
|---|---|---|
| `rate ≥ 1` (`trim`) | 1×, cut at the end of the scene; never sped up | 3 s scene: the first 3 s |
| `0.8 ≤ rate < 1` (`slow`) | slowed to `rate`× so it lasts exactly the scene (at most 1.25× slower) | 4.5 s scene: 0.889× |
| `rate < 0.8` (`hold`) | 0.8×, then the last frame is held with a slow zoom 1.00 → 1.04 until the end | 6 s scene: 5 s at 0.8×, 1 s held; 9 s: 4 s held |

T18a picks clips that cover the slot at ≤ 1.25× (`duration ≥ slot / 1.25`), so `hold` only happens with a clip chosen
by hand («Trocar clipe»). Apply that rule with the same numbers the service uses: `clip_frames / clip_fps` against
the slot (`slot_ms`), not a duration read from somewhere else. The service plans the fit from the request's
`clip_frames` and `clip_fps` (already checked against the probe), never from the probe's exact ratio, so it agrees
with the page and with Laravel at the 0.8 and 1.0 boundaries (a 999-frame clip at `29.97` into 1000 scene frames is
`trim`, not a 0.9999× slowdown).

**How it is rendered (both engines): the service pre-renders the fitted clip, the page plays it 1:1.** For a
`character_clip` render (HyperFrames: the root `data-composition-id` of the page; Remotion: `template`), the job:

1. checks `clip` (a `media/…` regular file of the scene folder), probes it with the same code as `POST /probe` and
   requires `clip_frames` and `clip_fps` (±0.0015) to match — at submit (422) and again when the job starts;
2. copies the scene folder with hard links into the job's work folder (`renders/.service/<id>/work/composition/`;
   the original folder is never written, not even `_vendor/`);
3. runs FFmpeg once (`lib/clip.mjs` `fitClipArgs`), opening the clip with `-protocol_whitelist file -format_whitelist
   <clip containers>` and taking the probed video stream (`-map 0:<index>`): `setpts` (speed), `fps=30`,
   `scale=iw*sar:ih` (square pixels), scale to cover 1920×1080 with the colours converted to BT.709 limited range
   (`in_color_matrix=auto:out_color_matrix=bt709:out_range=tv`), crop, `tpad=stop_mode=clone` (the held frame),
   exactly the scene's frames, no audio, H.264 CRF 12 without B-frames, BT.709 tags; writes it at
   **`media/_fitted_clip.mp4`** of the copy and checks its frame count and size;
4. HyperFrames only: replaces the page's `<video src="__CHARACTER_CLIP__">` with `src="media/_fitted_clip.mp4"` in
   the copy, and points `HYPERFRAMES_EXTRACT_CACHE_DIR` at the work folder;
5. renders the copy (HyperFrames `<video data-start="0" muted>`, Remotion `<OffthreadVideo muted>`); the page zooms
   the wrapper `#clip-frame` during a hold. Fitting and rendering share `RENDER_TIMEOUT_S` (a fit that eats it fails
   the job as `fit clip: timed out`, FFmpeg killed); the work folder goes with the job (also after a crash,
   `recover()`).

`/snapshots` of a `character_clip` page does the same in `renders/.staging/<uuid>/` (at 30 fps), so a still shows the
fitted clip too.

**Disk use** (T18g M2). The work folder holds the hard-linked copy (no extra bytes), the fitted clip, the partial
output and, for HyperFrames, the frames it extracts from the fitted clip (`extract-cache/`, JPEG). Peak of the work
folder measured while rendering (`tests/clip-integration.test.mjs`, files shared with the original not counted):

| Scene | Footage | HyperFrames | Remotion |
|---|---|---|---|
| 9 s (270 frames) | smooth test clip | 54.5 MB (fitted 6.6 + frames 26.8 + output/other 21.1), 207 KB per frame | 32.7 MB, 124 KB per frame |
| 30 s (900 frames) | smooth test clip | 153.7 MB (fitted 9.0 + frames 90.4 + other 54.2), 175 KB per frame | 82.0 MB, 93 KB per frame |
| 9 s (270 frames) | deliberately noisy (worst case) | 262.1 MB (fitted 79.4 + frames 164.0 + other 18.7), 994 KB per frame | 197.6 MB, 749 KB per frame |

So a clip scene needs well under 1 MB per scene frame, 30 s ≈ 150 MB for ordinary footage. The service estimates
`1.5 MB × scene frames` (`CLIP_WORK_BYTES_PER_FRAME`, 1.5× the noisy worst case) and, **right after the fit**, checks
again that `MEDIA_ROOT` has `RENDER_MIN_FREE_GB` **plus** that estimate free (the first check, before the fit, only
knew the minimum); otherwise the job fails with 507-style `not enough free disk space on MEDIA_ROOT: … plus ~N GB for
the frames of the character clip` (a snapshot answers 507). The check is skipped when `RENDER_MIN_FREE_GB` is 0.

Why a pre-render instead of `data-playback-rate` / `playbackRate` in each engine: the slowdown, the cut and the
held frame then have **one** implementation, frame-exact and identical in both engines, and each engine only has
to play a file 1:1 at the composition rate, which both do exactly. HyperFrames reads `<video>` sources from the
**static** HTML and extracts their frames with FFmpeg (a `src` set by a script would not be extracted), hence the
placeholder: lint skips `__…__` sources, so the template folder and T18a's scene folder lint clean, and the copy the
service renders (with the real file) lints clean too. Measured (tests/clip-integration.test.mjs, 06/12/2026): frame
*k* of every render equals frame *k* of the fitted clip (SSIM ≥ 0.997 HyperFrames, ≥ 0.998 Remotion, against
≈ 0.93–0.94 one frame off); the held frame zooms steadily (SSIM to the unzoomed frame 0.998 → 0.79 in both engines).

Errors (422 at submit; the same `error_code` on a job that fails when it starts):

| Code | When |
|---|---|
| `invalid_value` | `clip` is not a `media/…` path (or is `media/_fitted_clip.mp4`), `clip_frames` not an integer ≥ 1, `clip_fps` not in (0, 240] |
| `not_found` / `path_escape` / `invalid_path` | the clip is missing, a symlink or not a regular file |
| `invalid_media` | the clip has no video stream, or its container is not MP4/MOV/Matroska/WebM (a playlist or concat script named `.mp4`) |
| `clip_mismatch` | the clip's frames or fps differ from `clip_frames` / `clip_fps` (probe it again) |
| `busy` (503 at submit, `Retry-After: 1`) | the submit-time probe found every `PROBE_CONCURRENCY` slot taken; nothing is queued, retry |
| `insufficient_storage` (507 on a snapshot; the message of a failed job) | not enough free disk after the fit (see "Disk use") |
| `invalid_template` | a HyperFrames page without a root `data-duration` or without exactly one `src="__CHARACTER_CLIP__"` |
| `frame_mismatch` (job) | the fitted clip does not have the scene's frames at 1920×1080 without audio |
| null (job) | FFmpeg failed (`fit clip: exit …`, tail in `log_tail` with `[fit]` lines) |

Render time (arm64 Mac, 20M, 1 worker / 1 tab; the 960×720 test clip): HyperFrames 2.1–2.5 s per video second for
3–9 s scenes, 1.96 s for 30 s; Remotion 3.5–3.7 s per video second (30 s: 3.74 s), slower than its image templates
(2.1–2.2 s) because `<OffthreadVideo>` extracts every frame of the clip. The fit itself (one FFmpeg run) took
0.23–0.42 s for 3–9 s scenes (0.49 s for 9 s and 1.09 s for 30 s after T18g added the BT.709 conversion).

## `lottie` (T22b, decision 107)

A Lottie animation of the animation library (`animations`: Lottie JSON or dotLottie), **HyperFrames only**: it is not
in `REMOTION_TEMPLATES`, so `engine: "remotion"` with `template: "lottie"` is 422 `unknown_template` (T22a blocks it
in planning). Muted (no media element), with the common fades, corner logo and `section` kicker.

**Scene folder** (T22a writes it like any other): `index.html` (root `data-duration` = the scene length), **`lottie-fit.js`**
and **`lottie-guard.js`** (every file of `lottie/landscape/` is copied, as `HyperFramesTemplates::files()` already does),
`_shared/`, `media/animation.<json|lottie>`, `media/logo.<ext>`. The service adds `_vendor/gsap.min.js` and `_vendor/dotlottie/`.
`lottie-fit.js` and `lottie-guard.js` live in the template folder, not in `_shared/`, so the input hash of every other
template is unchanged (the hash of lottie scenes changes with T22d: the folder has one more file).

**Layouts.**
- `full`: the animation contain-fit (dotLottie `layout: contain`, centred) in `x 96–1824, y 150–1026`; with
  `on_screen_text` the area stops at `y 780`, above the lower third (whose top is at `y ≥ 804`), so the text never covers
  the animation.
- `right`: the animation contain-fit in `x 960–1824, y 150–930`; `section` and `on_screen_text` (as a title, ≤ 120,
  smaller above 60 graphemes) on the left half, no lower third.

**Fit** (`renderer/lib/lottie-fit.mjs`, pure; the page imports `lottie-fit.js`, a **byte-identical copy** —
`tests/lottie.test.mjs` fails when they differ; refresh with
`cp renderer/lib/lottie-fit.mjs renderer/templates/hyperframes/lottie/landscape/lottie-fit.js`). Scene frames
`n = ceil(data-duration × 30)` (README "Frames"), scene `s = n / 30`, animation `a = animation_frames / animation_fps`,
`rate = a / s`:

| Case | Playback | Example (60 frames at 30 fps = 2 s) |
|---|---|---|
| `loopable` | natural speed, frame = `(t × animation_fps) mod animation_frames` | 5 s scene: 2.5 loops |
| `0.8 ≤ rate ≤ 1.25` (`stretch`) | `rate`× (frame = `t × animation_frames / s`): lasts exactly the scene | 2.4 s: 0.833×; 1.6 s: 1.25×; 2.5 s: 0.8× |
| `rate > 1.25` (`cut`) | natural speed, cut at the scene end | 1 s and 1.5 s: the first 30 / 45 frames |
| `rate < 0.8` (`hold`) | 0.8×, then the last frame held | 3 s: frame 59 reached at 2.458 s, held to the end |

The frame is a function of the seek time alone: the page listens to `hf-seek` and calls `player.setFrame()` (dotLottie
renders synchronously into the canvas; fractional frames are interpolated, whole frames are snapped against float
error). The player is **not** pushed to `window.__hfLottie`: HyperFrames' Lottie adapter seeks those at natural speed
and would overwrite the fit. Loading (the animation fetch and the WASM compile) is the `window.__hf.buildReady['lottie']`
promise, so the first seek waits for it; a load error rejects it and the render fails. `animation_frames` and
`animation_fps` are checked against the file once it loads (the player's `totalFrames`, and `totalFrames / duration`,
within 0.001): a difference **rejects `buildReady`** and the render fails with «animation_frames 61 but the player
reports 60 frames» (or `animation_fps 25 but the player reports 30 frames per second`), because the scene would be
played at the wrong speed. With `ip ≠ 0` the file counts from `ip`: `animation_frames = op − ip`, and the player's frame 0
is the animation's first visible frame (tests: an animation with `ip` 30 shows the same frames as one with `ip` 0).
Measured (tests/lottie-integration.test.mjs, grey-ramp animation): the animation
frame on screen is within **0.34 frames** of `lottieFrameAt()` on every frame of every case (the test tolerance is 0.6; 0.31 for the `ip` 30 case); two renders of the same
scene are frame-identical (72/72 `framemd5`); a `.lottie` and the same animation as JSON give identical frames.

**No network (T22d).** The dotLottie library carries CDN URLs: `https://cdn.jsdelivr.net/npm/@lottiefiles/dotlottie-web@<v>/dist/dotlottie-player.wasm`
(its default WASM URL) and `https://unpkg.com/…` (backup), plus a buffered-fetch retry. The page does two things about it:
1. It calls `DotLottie.setWasmUrl('./_vendor/dotlottie/dotlottie-player.wasm')`, which also drops the backup URL: a local
   WASM that fails to load (corrupt, wrong file) ends in «WASM loading failed from all sources», not in a CDN fetch.
2. **`lottie-guard.js`**, a classic script that is the first one in the body (before the module imports the library),
   replaces `fetch`, `XMLHttpRequest.prototype.open` and `WebAssembly.instantiateStreaming` / `compileStreaming` with
   versions that refuse any URL not of the page's own origin (`data:` and `blob:` are allowed). A refused request is
   recorded in `window.__lottieNetworkGuard.hits` and rejects `buildReady` with «network request blocked (fetch
   https://cdn… ): …», so the render **fails**: never a `done` scene with an empty stage, never a request leaving
   the container. The page also refuses to start the player when the guard did not load.

Tests: the guard in `vm` (own files pass; CDN URLs, other ports/hosts, `//host`, `ftp:` and unparsable URLs are refused
without calling the real function; listeners; `file://` pages); a real render with a corrupt local WASM (manifest
matching its hash, so the service trusts it) fails with no CDN contact; and a real render of the page **without** the
`setWasmUrl` line, where the library's default CDN URL is requested, fails with the guard's message.

*Blocking outbound for every template.* The service cannot pass Chrome flags (so no `--host-resolver-rules`):
HyperFrames builds its Chrome arguments itself (`buildChromeArgs` in `hyperframes/dist/chunk-5JNYM57G.js`) and neither
the CLI nor an environment variable adds to them. The only network switch found in 0.10.x is the environment variable
`PRODUCER_RESTRICT_PAGE_NETWORK=true`, which sends the page through a local capture proxy (`publicOnly`, with
`logRefusal`) meant to keep a page off non-public addresses; it is not an outbound block and it was not enabled or
tested here. A real block for all templates is a compose-level choice (a renderer network with `internal: true`, which
the app would reach through a second network): left to the orchestrator, nothing changed for the other templates.

**dotLottie in the image.** `@lottiefiles/dotlottie-web` **0.83.2** (MIT) is pinned in `renderer/package.json` + lockfile.
At image build `bin/install-vendor.mjs` checks the installed version and the sha256 of `dist/index.js`,
`dist/dotlottie-player.wasm` and `LICENSE` against `renderer/vendor.lock.json` (the T21 values) and copies them to
`/opt/renderer-vendor/dotlottie/` with a `manifest.json`. For a page whose root `data-composition-id` is `lottie`, the
service writes the three files to `_vendor/dotlottie/` before each render and snapshot. Each file is copied to a temporary
name in the same folder (`.<name>.<32 hex>.tmp`) and renamed over the old one, so an earlier copy is replaced, never written in
place (a mirrored folder whose files are hard links to another copy keeps the other copy's data), and a reader never sees
a half-written file; a temporary file left by a killed service is removed on the next install. It
refuses (422) a `_vendor` that is not a folder, a `_vendor/dotlottie` that is a symlink or not a folder, or one holding
any other entry (`invalid_path`, also at submit). `/health` reports `dotlottie` (the version, once every manifest file
matches its sha256; null otherwise; not part of `ok`); Laravel puts it in the hash of lottie scenes.

Errors (422 at submit; the same `error_code` on a job that fails when it starts):

| Code | When |
|---|---|
| `invalid_value` | `animation` not a `media/….json`/`.lottie` path; `animation_frames` not an integer 1–36 000; `animation_fps` not a number in (0, 240]; `loopable` not a boolean; `layout` not `full`/`right` |
| `not_found` / `invalid_path` | the animation file is missing / not a regular file |
| `invalid_path` / `path_escape` | `_vendor` or `_vendor/dotlottie` that is not the service's (see above) |
| 503 `engine_unavailable` | the image has no verified dotLottie files (`/health` `dotlottie` null) |

**`.wasm` MIME warning.** The HyperFrames render file server has no content type for `.wasm` (its table in
`hyperframes/dist/chunk-5JNYM57G.js` lists no `.wasm`, so it is not `application/wasm`); Chrome logs
`WebAssembly.instantiateStreaming failed because your server does not serve Wasm with application/wasm MIME type` and
dotLottie falls back to `WebAssembly.instantiate`, once per page load. The service does not control that server, so
it stays as it is: harmless (same frames, the fallback costs milliseconds at load).

Render time (arm64 Mac, `quality: high`, 20M, 1 worker): 30 s loop scene 48.1 s (**1.60 s per video second**); 4 s
scene 6.9 s (1.73); 5 s 7.9 s (1.57); 2.4–3 s scenes 1.9–2.2; 1 s scenes ~2.6 (start-up dominates).

## `thumbnail` (T15, decisions 73, 99)

`thumbnail/landscape/index.html` is not a scene: it is the YouTube thumbnail, **1280×720**, captured with
`POST /snapshots` (never rendered to video), and `bin/lint-templates.mjs` / `stageTemplate()` do not know it (they
list the scene keys). Lint it with `hyperframes lint renderer/templates/hyperframes/thumbnail/landscape` (0 errors,
0 warnings; a staged folder too).

Folder (written by the Laravel side, `ThumbnailCompositor`): `thumbnails/<video_id>/<hash>/composition/` with this
`index.html` (its single `data-duration="1"` kept), `_shared/`, `media/art.jpg` (the Gemini art, 16:9, no text) and
`media/logo.<ext>` when the channel has one. One snapshot per layout at `0.5` s; the page is static (final state from
t = 0).

| Variable | Type | Default | Notes |
|---|---|---|---|
| `art` | `media/…` | `""` | background, cover-fit |
| `text` | string ≤ 120 | `""` | headline as given (no uppercase), heavy weight, thick outline + shadow; auto-fit: the largest size from 124 px down to 40 px that fits its box in at most 3 lines without breaking a word (clamped to 3 lines below that) |
| `layout` | `left` \| `bottom` \| `center` | `left` | `left`: text box over the left 45 % on a gradient scrim of `color_background`, accent bar above; `bottom`: band of `color_background` across the lower third with a `color_primary` stripe on top; `center`: darkened art, centred text, accent chip under it |
| `color_primary`, `color_background`, `color_text` | `#rrggbb` | as above | accent, scrim/band, text |
| `font_heading` | string | `Inter` | headline font |
| `logo` | `media/…` | `""` | small, top right |

Measured on the arm64 Mac (05/12/2026, 1376×768 sample art): every snapshot 1280×720 PNG, ~1 s each (2 s for the
first of a run); 0.47–0.64 MB with a smooth illustration, ~1.6 MB with a noisy worst case. The Laravel side requires
exactly 1280×720, keeps a PNG up to 2 000 000 bytes and converts a bigger one to JPEG (q90, then q80).

## Rules for templates

1. **Self-contained, no network.** Every file a template uses lives in the scene folder. No CDN, no web fonts from
   URLs, no `fetch`/XHR. Fonts in the image: Inter (`fonts-inter`, OFL), Noto (incl. CJK and emoji), Liberation,
   DejaVu, FreeFont.
2. **GSAP** comes from `<script src="_vendor/gsap.min.js"></script>`, written by the service (GSAP 3.15.0 vendored by
   the pinned `hyperframes` package) before every render and snapshot; a `lottie` page also gets `_vendor/dotlottie/`
   (see `lottie`) and a `generated_animation` page `_vendor/three/` (three.js 0.187.0, T24b; written into the copy the
   service renders, never into the scene folder, T24c). Do not commit a `_vendor/` folder.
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
     `window.__timelines['<key>'] = tl;` (lint looks for it there). It ends exactly at the root `data-duration`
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
- `POST /lint {composition_dir}` (T24b) → 200 `{ok, errors: [{rule, message, line?}], warnings}` for a
  `generated_animation` scene folder: its shape rules plus `hyperframes lint` on a staged copy. Contract, the shape
  rules (422 `invalid_composition` on `/renders` and `/snapshots`), the runtime guard, the deadline
  (`GENERATED_TIMEOUT_BASE_S` + `GENERATED_TIMEOUT_PER_S` × seconds, T24c), the profile and temp limit
  (`GENERATED_TEMP_MAX_MB`, T24e) and how page errors fail a job:
  `generated_animation/landscape/README.md`. A generated page's variables go right after its guard script (at the
  offset of the prefix check), not at the top of `index.html`.
- `POST /probe {path}` (T18b; T18a probes a staged clip before adding it to the bank) → 200
  `{duration_ms, frames, fps, width, height, codec, pix_fmt, has_audio}`. Synchronous ffprobe (argument array, local
  file only), **20 s** at most including the frame count. `path` is relative to `MEDIA_ROOT` — which is the root of
  Laravel's `local` disk (`storage/app/private`), so the path Laravel has in `character_clips.path` (and the
  `composition_dir` of a scene) is sent as it is — under the same lexical rules as every path, and is reached
  **without any symlink** (each segment is `lstat`ed; none is followed).
  - **Containers:** the file is opened with `-format_whitelist mov,mp4,m4a,3gp,3g2,mj2,matroska,webm` and its
    `format_name` must be one of them, whatever the file is called: a playlist (`#EXTM3U`) or a concat script
    (`ffconcat version 1.0`, which ffprobe reads as format `concat` and follows to other files) named `.mp4` is
    `invalid_media` (T18g M1). The same whitelist is on every ffprobe/FFmpeg run on a clip (the frame counts and the
    fit), next to `-protocol_whitelist file`.
  - `frames`: the container's `nb_frames`; when absent (WebM, Matroska, some MOV) the video **packets** are counted
    (`-count_packets`, no decoding; one packet is one frame for these codecs, checked against the decoded count) and
    only when that gives nothing the frames are decoded and counted (`-count_frames`), all within what is left of
    the 20 s. `fps`: the stream's average rate (`avg_frame_rate`, else `r_frame_rate`), at most 3 decimals
    (`29.97`). `duration_ms`: the stream's duration, else the container's, else `frames / fps`. `has_audio`: any
    audio stream. Attached pictures (a cover) are not video: the video stream is found by its own index, and every
    later step (counting, the fit) takes that stream (`-select_streams <index>`, `-map 0:<index>`).
  - Errors: 404 `not_found` (missing file or folder); 422 `path_escape` (a symlink anywhere along the path, `..`,
    absolute, reserved folder), `invalid_path` (a folder, a segment starting with `-`), `unknown_field`,
    `invalid_media` (no video stream, unreadable, a container outside the list, no countable frame); 504
    `probe_timeout`; 503 `busy` + `Retry-After: 1` when `PROBE_CONCURRENCY` (default 2) probes already run — the
    submit-time check of a `character_clip` render (`POST /renders`) takes a slot of the same pool, so it can answer
    503 `busy` too (retry; nothing is queued), while the probe a running job makes when it starts waits for none
    (T18g L5); 401 without the token.
  - Closing the connection kills the ffprobe. The answer is what the service itself uses for `character_clip`, so
    T18a's `clip_frames`/`clip_fps` always match.
  - Accepted race (T18g L6): the symlink walk and ffprobe's `open` are two steps, so a writer that can swap the file
    in between could make the probe read another file of the container. The endpoint needs the token and returns only
    metadata (duration, size, codec, frame count), and the fit reads the copy in the job's work folder, so this is
    left as it is.

  ```json
  {"duration_ms": 4000, "frames": 100, "fps": 25, "width": 960, "height": 720, "codec": "h264", "pix_fmt": "yuv420p", "has_audio": true}
  ```

Renders and assemblies share one id space, one FIFO and `RENDER_CONCURRENCY`. Submitting an id that belongs to the
other kind is 409 `id_conflict`; `GET` of the other kind's endpoint is 404. Statuses carry `kind`
(`render` | `assembly`).

Refused by the service (422): a composition folder that contains a symlink anywhere; any path segment starting with
`-`; any path under `renders/.service/` or `renders/.staging/` (the service's own state: `renders/.service/<id>/` holds
the job's `status.json`, `variables.json` and the `work/` folder); variables with a `__proto__`, `constructor` or
`prototype` key at any depth. Before every render, assembly and snapshot the service checks that `MEDIA_ROOT` and the
temp dir have at least `RENDER_MIN_FREE_GB` (default 10) free: a job fails with that reason, a snapshot answers 507.

## `POST /renders` with `engine: "remotion"` (T16a, decisions 7, 70, 102)

The same five scene templates exist as React compositions (`renderer/remotion/src/`), with the **same variables,
names, defaults and cleaning rules** as the HTML templates above (a port of `_shared/scene.js`), the same layout and
CSS (`_shared/scene.css` is imported as is), and the same motion: each template's tweens are in
`remotion/src/scenes.js`, evaluated as a pure function of `useCurrentFrame()`; `tests/remotion-templates.test.mjs`
runs them against the real GSAP of the image and requires the same values on every frame (|Δ| < 10⁻⁴).

Versions (exact, `renderer/package.json` + lockfile, `npm ci`): `remotion`, `@remotion/renderer` **4.0.548**,
`react`, `react-dom` **19.3.1**; `@remotion/bundler` 4.0.548 only in the build stage. The compositor is the
lockfile's `@remotion/compositor-linux-<arch>-gnu`. The bundle is built at **image build** into `/opt/remotion-bundle`
(outside `/srv/renderer`, which compose bind-mounts); the service never bundles. Renders use the image's
chrome-headless-shell (never a download), media from a per-job server on 127.0.0.1, no licence key (no usage event
is sent; free licence, decision 70): they work offline. Remotion concurrency (browser tabs per render) is
`REMOTION_CONCURRENCY`, default 1.

Request (`X-Renderer-Token`; unknown fields → 422 `unknown_field`; `composition` and `workers` are unknown here):

| Field | Type | Default | Rule |
|---|---|---|---|
| `id` | string | — | as for HyperFrames; **one id space for both engines** |
| `engine` | `"remotion"` | `"hyperframes"` | anything else → 422 `invalid_value` |
| `template` | string | — | `image_motion`, `timeline`, `labeled_diagram`, `narrator_card`, `character_clip`; else 422 `unknown_template` |
| `composition_dir` | path | — | relative, confined, no symlink inside; holds only `media/…` (no `index.html`, no `_shared/`) |
| `output` | path | — | `.mp4`, as for HyperFrames |
| `fps` | int | `30` | 1–240 |
| `frames` | int | — | **required**, ≥ 1 (≤ 86 400 × fps); missing or invalid → 422 `invalid_value` |
| `quality` | string | none | `draft` = x264 `veryfast` + JPEG frames q80; anything else = `medium` + q95 |
| `video_bitrate` | string | `"20M"` | same syntax as HyperFrames |
| `variables` | object | `{}` | the template's variables; `duration_s`, when sent, must equal `frames / fps` within 1 µs, else 422 `duration_mismatch` (T14c's 6-decimal value passes) |

```json
{"id": "scene-…-a1", "engine": "remotion", "template": "labeled_diagram",
 "composition_dir": "renders/<video>/scenes/<scene>/<hash>/composition", "output": "renders/<video>/scenes/<scene>/<hash>/scene.mp4",
 "fps": 30, "frames": 127, "video_bitrate": "20M",
 "variables": {"duration_s": 4.233333, "image": "media/image.jpg", "title": "Safety brake", "highlight_label": "Spring pawl", "…": "…"}}
```

Answers and status: exactly as for HyperFrames (202 new / 200 known; `GET /renders/{id}`; `progress` from Remotion's
`onProgress`; `started_at`; `log_tail`; timeouts; restart → `failed` `interrupted`), plus `engine` (`hyperframes`
for every HyperFrames status, also those persisted before this field existed). The same id with the other engine is
409 `id_conflict` (both ways). Other errors:

| Code | When |
|---|---|
| 503 `engine_unavailable` | at submit, Remotion is not usable (no bundle, no `@remotion/renderer`, no headless shell); the message says why, as `/health` `remotion_problem` does. `/health` itself stays 200 when HyperFrames is fine |
| `frame_mismatch` (job `failed`) | the MP4 does not have exactly `frames` frames |
| `invalid_output` (job `failed`) | the MP4 is not H.264, not 1920×1080, not at `fps`, not `yuv420p`, or has an audio stream (checked with ffprobe before the rename) |
| `path_escape` / `not_found` | as for HyperFrames, at submit and again when the job starts; the child also refuses a `media` that is a symlink or not a folder |
| null + `error` text | the Remotion child failed (`remotion render: exit 1 — …`) or wrote nothing |

Output: H.264 High, `yuv420p`, BT.709 tags, `fps`, exactly `frames` frames, no audio track, time base 1/15360 (the
same as the HyperFrames scenes: Remotion's forced 90000 timescale is removed, otherwise the concat in `/assemblies`
miscounts frames — a 127 + 50 frame mix became 1037). Written in the job's work folder, renamed over `output`.
`/assemblies` accepts Remotion and HyperFrames scenes in the same list (tested: 127 + 50 frames → 177; each segment
of the final matches its scene, SSIM ≥ 0.994 after the 8M delivery encode, and the final decodes without errors).
The same scene rendered twice gives identical frames (`framemd5`, tested).

**Missing media.** A media file named in the variables but absent from `media/` **fails** a Remotion render
(`Error loading image with src: …/media/image.jpg. Failed 3 times`), after Remotion's retries. HyperFrames renders the
same scene without the image (tested both). T16b's writer copies every media file the plan names, so this only
happens when a file is lost between planning and rendering.

**Processes and temporary files (T16d).** The Remotion child runs with `TMPDIR` (and `TMP`, `TEMP`) set to the job's
work folder `renders/.service/<id>/work/`; its job file `remotion-job.json` is written there too. Chrome's profile
(`--user-data-dir=<work>/puppeteer_dev_chrome_profile-…`) and Remotion's temporary folders therefore live below it
and go away with it: after every render (done, failed, timed out, cancelled) and in `recover()` after a crash.
Remotion 4.0.548 starts Chrome with `detached: true` (`@remotion/renderer/dist/browser/BrowserRunner.js:167`), so
Chrome leads its own process group and the service's group kill does not reach it (Remotion also wraps it in
`setpriv --pdeathsig SIGKILL`, present in the image). The child prints the browser pid (`@remotion-browser
{"pid":…}`); after the child ends the service SIGKILLs that pid's group, then any process whose command line still
names the work folder (`/proc/*/cmdline`; a pid whose command line does not name it is never touched). Tested with a
real Chrome: a timeout and a shutdown leave no Chrome process, no work folder and nothing new in `/tmp`.

**Network.** While a Remotion render runs, every listening socket of the container other than the service port is on
loopback: Remotion's bundle server (`127.0.0.1:3000`…), the per-job media server (`127.0.0.1:<random>`), Chrome's
DevTools (`127.0.0.1:<random>`) and Docker's DNS (`127.0.0.11`) (tested by reading `/proc/net/tcp*` during a render).
Remotion has no host option for its server and does not need one: `serve-static.js` binds `127.0.0.1`. Before it
binds, its port finder (`get-port.js`) briefly opens and closes a test listener on each of `::1`, `127.0.0.1`, `::`
(only when the container has a non-internal IPv6 address) and `0.0.0.0` for the candidate port, and closes each one
as soon as it is listening; no request is served on those. The test samples only after frames started, past that
phase.

`/health` reports Remotion apart from the service status (T16d): `ok` and the 200/503 status depend only on the
HyperFrames tools (`hyperframes`, `ffmpeg`, `chromium`), so a broken Remotion never takes HyperFrames down.

| Field | Meaning |
|---|---|
| `remotion` | version of `@remotion/renderer`, null when the child cannot report it |
| `remotion_bundle` | **SHA-256 of the bundle content** (every regular file below `/opt/remotion-bundle` except `bundle.json`, sorted by path, hashed as `<path>\0<bytes>\0`; `remotion/bundle-hash.mjs`), computed from the files on the **first** `/health` and then cached; null when there is no bundle |
| `remotion_ok` | Remotion renders can run: version, bundle, the headless shell and FFmpeg are there |
| `remotion_problem` | why not (null when `remotion_ok`), e.g. `no Remotion bundle (index.html) in /opt/remotion-bundle` |
| `remotion_bundle_stale` | true when the bundle's `bundle.json` `source_sha256` differs from the sources mounted at runtime (`remotion/src/**`, `_shared/scene.css`, the five scene `index.html`): the image was not rebuilt after a change (also logged once); null when unknown. A warning only: renders keep running |
| `clip_fit` | **SHA-256 of how a character clip is fitted**: `lib/clip.mjs` (FFmpeg arguments, checks) and `remotion/src/clip-fit.js` (the speed/trim/hold rule), hashed as `<file name>\0<bytes>\0` in that order, computed once per process (T18g). Laravel puts it in the input hash of a `character_clip` scene, so a change of the fit invalidates the renders made with the old one; null when a file cannot be read. Not part of `ok` |
| `dotlottie` | version of the dotLottie files in the image (`/opt/renderer-vendor/dotlottie/`, decision 107), once every file of its `manifest.json` matches its sha256; null otherwise. Laravel puts it in the input hash of a `lottie` scene. Not part of `ok` |
| `three` | version of the three.js files in the image (`/opt/renderer-vendor/three/`, T24b), same check; null otherwise (generated_animation renders and `/lint` answer 503 `engine_unavailable`). Not part of `ok` |

Any change of what the browser loads changes `remotion_bundle`; rebuilding the image from the same sources gives the
same value: the bundle stage builds the bundle **twice** and fails unless both hashes are equal.

`remotion/src/templates.css` is **generated** from the `<style>` blocks of the five scene HTML templates
(`remotion/templates-css.mjs`; each rule scoped to `#root[data-composition-id="<key>"]`); the build regenerates it and
`tests/remotion-parity.test.mjs` fails when the committed copy differs. After changing a template's CSS:
`docker compose run --rm --no-deps -T renderer node remotion/build.mjs --print-css > renderer/remotion/src/templates.css`.
The same test runs each HTML template's inline script in `vm` (real `_shared/scene.js`, a recording GSAP stub) and
requires the same tweens as `remotion/src/scenes.js` (target, from/to, duration, ease, position, in order).

Dev: `docker compose run --rm --no-deps -T renderer node bin/compare-engines.mjs <key> [--at=2] [--duration=4] > out.png`
renders a template with both engines and writes the two frames side by side (times and SSIM on stderr).

### Measured (arm64 Mac, 06/12/2026; 20M, 1 worker / 1 tab)

Settings: HyperFrames `quality: high` = frames captured as **JPEG q100**, x264 preset **`fast`** (its `ENCODER_PRESETS.high`),
no B-frames; Remotion defaults = frames captured as **JPEG q95** (`jpegQuality`), x264 preset **`medium`**
(`lib/args.mjs` `remotionEncoding`), 2 B-frames. Both at `-b:v 20M`. Part of the gap below is the slower x264
preset on the Remotion side.

| Template | 4 s: HyperFrames | 4 s: Remotion | 30 s: HyperFrames | 30 s: Remotion | SSIM at 50 % |
|---|---|---|---|---|---|
| `image_motion` | 7.3 s | 10.3 s | 47.4 s | 66.4 s | 0.980 |
| `timeline` | 7.3 s | 10.4 s | 47.6 s | 63.7 s | 0.989 |
| `labeled_diagram` | 8.5 s | 11.1 s | 48.5 s | 66.4 s | 0.978 |
| `narrator_card` | 7.9 s | 10.9 s | 52.3 s | 64.0 s | 0.987 |

Remotion costs ~2.1–2.2 s per video second against ~1.6–1.7 s for HyperFrames, here, at the same output.

## `POST /assemblies` — final mix and delivery encode (decisions 68, 75, 90)

Request (JSON, header `X-Renderer-Token`; unknown fields → 422 `unknown_field`):

| Field | Type | Default | Rule |
|---|---|---|---|
| `id` | string | — | `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`; idempotent |
| `scenes` | list | — | 1–2000 entries, in order. Each is a path string or `{path, frames?}`; `.mp4` only; all the same width, height and codec, frame rate exactly `fps` |
| `scene_frames` | list of int | none | optional, one frame count per scene (1–1 728 000), parallel to `scenes`; a scene must not get `frames` both ways |
| `narration` | path | — | `.wav .mp3 .m4a .aac .flac .ogg .opus`, any rate, mono or stereo; at most 2 frames longer than the video |
| `music` | path | none | same extensions, ≥ 1 s; omitted = no music (decision 83) |
| `output` | path | — | `.mp4` below `renders/`, not one of the inputs |
| `fps` | int | `30` | 1–120 |
| `video_bitrate` | string | `"8M"` | `8M`, `8000k` or bits; 100k–100M; maxrate ×1.25, bufsize ×2 |
| `gop` | int | `15` | 1–600; closed GOP, `-sc_threshold 0` |
| `loudness` | object | `{integrated: -14, true_peak: -1, lra: 11}` | integrated −70…−5, true_peak −9…0, lra 1…50; keys optional |
| `music_gain_db` | number | `-18` | −60…12; music level in the pauses **relative to the narration** (see step 4) |
| `duck` | object | `{reduction_db: 18, attack_ms: 20, release_ms: 400}` | 0…40, 0.01…2000, 0.01…9000; `reduction_db: 0` = no ducking |
| `music_crossfade_ms` | int | `2000` | 0…30000; at most half the music length is used |
| `music_fade_out_ms` | int | `3000` | 0…60000 |

T14c sends `scenes: [{path: "renders/<video>/scenes/<scene_id>/scene.mp4", frames: n_i}, …]` (frames from
"Frames" above). Plain strings stay accepted; frames are then not checked per scene.

Paths: relative to `MEDIA_ROOT`, no `..`, no segment starting with `-`, no control characters (also after following
symlinks: the scene list is line based), not under `renders/.service` or `renders/.staging`, no symlink leading
outside, no symlink at `output` (422 `invalid_path` / `path_escape`); inputs must exist (422 `not_found`).

Checked at submit (422, nothing queued) **and again when the job starts** (job `failed` with the same `error_code`):

| `error_code` | When |
|---|---|
| `invalid_media` | a scene without a readable video stream or not an MP4 (ffprobe `format_name` without `mp4`); narration or music without an audio stream |
| `scene_mismatch` | a scene's width, height, frame rate or codec differs from the first scene's |
| `fps_mismatch` | a scene's frame rate is not exactly `fps` |
| `frame_mismatch` | a scene's frame count (`nb_frames`) differs from its `frames` |
| `narration_longer_than_video` | narration > video + 2 frames (the video is the sum of the scene frames ÷ `fps`) |
| `music_too_short` | music under 1 s, or more than 1000 loops needed to cover the video |

Probing at submit costs one ffprobe per scene (4 at a time, ≈ 30–50 ms each: about 15–25 s for 2000 scenes) plus
two for the audio; T14c's HTTP timeout for the submit must allow for it (L10).

Answers: 202 with the status (new id), 200 with the current status (known id), 409 `id_conflict`, 401, 413, 422.

`GET /assemblies/{id}` → 200:

```json
{
  "id": "video-123-final", "kind": "assembly", "status": "queued|running|done|failed",
  "progress": 0.42, "output": "renders/video-123/final.mp4", "duration_ms": 1803000, "size_bytes": 1812345678,
  "frames": 54090, "narration_ms": 1802310, "padded_ms": 690, "trimmed_ms": 0, "music_gain_db": -25.3,
  "loudness": {"integrated": -14.0, "true_peak": -1.5, "lra": 6.2, "normalization_type": "linear"},
  "video": {"codec": "h264", "profile": "High", "width": 1920, "height": 1080, "fps": 30, "gop": 15},
  "warnings": [{"code": "loudness_off_target", "message": "…"}],
  "error": null, "error_code": null, "log_tail": ["[video] …", "[mux] …"],
  "created_at": "…", "started_at": "…", "finished_at": "…"
}
```

- `frames`, `duration_ms`, `loudness`, `video` are measured on the delivered file (ffprobe, ffmpeg
  `ebur128=peak=true`); `narration_ms` is the narration's length, `padded_ms` the silence added after it,
  `trimmed_ms` what was cut (≤ 2 frames), `music_gain_db` the gain applied to the music track (null without music).
  All null until `done`.
- `loudness.normalization_type` is what loudnorm's second pass did: `linear` (one gain for the whole mix) or
  `dynamic` (loudnorm switched to its limiter because the linear gain would break the true-peak ceiling; common
  with speech-like peaks). Reported, not a warning.
- `warnings` (job still `done`): `loudness_off_target` (|I − target| > 1 LU), `true_peak_over` (peak above
  `true_peak`), `loudness_unmeasured`. T14c shows them on the video page.
- `error_code` on `failed`: one of the codes above, `frame_mismatch` also when the encoded video does not have the
  sum of the scene frames, `interrupted` (restart), or null for other failures (a step's exit status, timeout,
  unreadable delivered file; the `error` text says which step).
- `progress` comes from FFmpeg `-progress` (weights: video 65 %, audio passes 30 %, final check 5 %). `log_tail`
  keeps the last 50 FFmpeg lines (progress lines excluded), each prefixed with its step. A job running when the
  service stops or restarts ends `failed` with `error` starting `interrompido`. `output` is written only when the
  job succeeds (temporary file in `renders/.service/<id>/work/`, then renamed).

Pipeline, one FFmpeg/ffprobe process per step (argument arrays, no shell, every input opened with
`-protocol_whitelist file`), work files in `renders/.service/<id>/work/`, each step limited by what is left of
`RENDER_TIMEOUT_S` (a step past it fails the job and the work folder is removed):

1. ffprobe of every scene, the narration and the music (the checks above).
2. Video: concat demuxer over a list the service writes (absolute paths, `-safe 0`) → libx264 `medium`, High,
   yuv420p, CFR `fps`, BT.709 tags (`-colorspace/-color_primaries/-color_trc bt709 -color_range tv`, like the
   HyperFrames scenes), `video_bitrate` (maxrate ×1.25, bufsize ×2), `-g gop -keyint_min gop -sc_threshold 0
   -flags +cgop -bf 2`. No faststart on this intermediate. (x264 caps `keyint_min` at `gop/2+1`; with `scenecut=0`
   no extra key frames.) Its frame count must equal the sum of the scenes' (`frame_mismatch`).
3. Loudness of the narration and of the music track, each alone (loudnorm analysis). The narration sets the ducking
   key level (key normalised to −20 LUFS, compressor ratio 20, threshold so speech is reduced by ≈ `reduction_db`).
4. Music level (M5): gain = `narration LUFS + music_gain_db − music LUFS`, so in the pauses the music sits
   `music_gain_db` (default −18 dB, decision 68) below the narration whatever the track's own level; ducking takes
   `reduction_db` more off under speech. With an unmeasurable narration or music (silence) the gain is
   `music_gain_db` itself. Measured: gap 18.7 dB below the narration, 21.9 dB extra reduction under speech.
5. Music loop (L5, L6): a track at least as long as the video is used as it is; a shorter one is first turned into
   one loop unit in the work folder (the track opened once, `asplit` into the copies that cover the video plus one
   spare, `acrossfade` at each join, FLAC), then read with `-stream_loop -1` and padded with silence (`apad`) before
   being trimmed to the video, so it can never end early.
6. Loudness of the full mix (loudnorm pass 1). The mix: narration → 48 kHz stereo, padded/trimmed to the video;
   music → 48 kHz stereo, trimmed, faded out, at the gain of step 4, `sidechaincompress` keyed by the narration;
   `amix` without normalisation.
7. Same mix with loudnorm pass 2 (`linear=true`, measured values; falls back to one pass when the measure is not
   finite, e.g. silence), AAC-LC 48 kHz stereo 384 kbps, muxed with the copied video, cut to the video length,
   faststart (`moov` before `mdat`). The loudnorm true-peak target is `true_peak − 0.5 dB`, the head-room AAC needs.
8. EBU R128 measure (`ebur128=peak=true`) and ffprobe of that file (a probe that fails, or a frame count that
   differs from the video's, fails the job), then the rename into `output`.

## Rendering notes (measured on the arm64 Mac, 05/12/2026)

- With `workers = 1` HyperFrames streams frames straight into FFmpeg; with 2 or more it writes them to disk first
  (~25 GB/min at 1080p), which is why the service allows it only for compositions of at most 120 s (decision 86).
- `quality: draft` encodes H.264 Constrained Baseline; `delivery`/`high` encode H.264 High.
- A 4 s scene template renders in 7.4–8.6 s at `quality: high` (about 2 s per second of video, 1 worker):
  plan ~1 h of scene renders for a 30-min video before the assembly. Scene renders carry BT.709 tags (tv range).
- The assembly of the 6 s test video takes about 1.4 s; 50 scenes / 68 s at 320×180 take 7.4 s; its video step is
  the bulk (libx264 `medium`).
- HyperFrames passes `--disable-dev-shm-usage` to Chrome, so the container's small `/dev/shm` is not a problem.

## Dev tools (renderer image)

- `node bin/lint-templates.mjs [key…]` — lint every template folder and a staged scene of each (for `character_clip`
  also the service's copy with the fitted clip).
- `node bin/preview-template.mjs <key> [--at=1.5] [--duration=4] [--vars=<json>] > still.png` — a still on stdout
  (sample media generated with FFmpeg); `--render [--frame=<s>]` renders the scene and prints time and ffprobe.
