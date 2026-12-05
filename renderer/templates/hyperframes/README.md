# HyperFrames templates — contract (T11, for T14)

One folder per `templates.key` (the neutral key of decision 7/34), e.g. `timeline/`, `labeled_diagram/`, `narrator_card/`.
The Laravel side validates `visual.params` against the template's `params_schema` at import; this folder only renders.

```
renderer/templates/hyperframes/<key>/
  landscape/index.html     1920×1080 (long video, decision 67)
  portrait/index.html      1080×1920 (Shorts, decision 67)
  assets/…                 optional: images, fonts, CSS, extra JS used by both variants
```

## Rules

1. **Self-contained, no network.** Every file a template uses lives in its folder (or comes from the scene's own media
   copied next to it by T14). No CDN, no web fonts from URLs, no `fetch`/XHR. Fonts: the image has Noto (incl. CJK and
   emoji), Liberation, DejaVu and FreeFont; anything else goes in `assets/` as a local file.
2. **GSAP** is not part of the template. Load it with `<script src="_vendor/gsap.min.js"></script>` (path relative to the
   composition's `index.html`). The renderer service writes that file (GSAP 3.15.0, the copy vendored by the pinned
   `hyperframes` package) into the composition folder before every render and snapshot, overwriting it. Do not commit
   a `_vendor/` folder, and do not make it a symlink (the service refuses).
3. **Composition structure** (HyperFrames 0.10.15):
   - root element `<div id="root" data-composition-id="<id>" data-width="1920" data-height="1080" data-duration="<s>">`
     (`1080`/`1920` in the portrait variant); the size is fixed per variant, never computed;
   - every timed element is a direct child of the root with `class="clip"`, `data-start`, `data-duration` (seconds) and
     optionally `data-track-index` (display only); nested structure inside a clip belongs in a sub-composition
     (`data-composition-src`), otherwise `hyperframes lint` warns;
   - audio: `<audio src="…" data-start data-duration data-volume>`; the final mix and loudness are T14's job (decision 68);
   - one paused GSAP timeline registered as `window.__timelines["<id>"] = gsap.timeline({ paused: true })`, positions
     given as absolute times (`tl.to(el, vars, 1.5)`). No `requestAnimationFrame`, timers or `Date.now()` for motion:
     the renderer seeks frame by frame.
4. **Variables.** Declare every parameter on the `<html>` element and read them only through
   `window.__hyperframes.getVariables()`:
   ```html
   <html data-composition-variables='[{"id":"title","type":"string","label":"Title","default":"…"}]'>
   ```
   Keys are the template's `params_schema` properties (the scene's `visual.params`) plus whatever T14 adds (channel style
   colours, logo path, duration). Values arrive as JSON; templates must handle a missing optional key with the
   declared default and must treat every value as text (`textContent`, never `innerHTML`).
5. **Lint clean.** `hyperframes lint <folder>` reports 0 errors and 0 warnings for both variants.

## How the service is called (T14, T15)

All paths are relative to `MEDIA_ROOT` (`storage/app/private` on the `media` volume). T14 copies the template variant
(and the scene media) into a composition folder such as `renders/<video_id>/composition/`, then:

- `POST /renders {id, composition_dir, composition?, output, fps?, quality?, workers?, video_bitrate?, variables?}`
  → 202; poll `GET /renders/{id}`. `variables` are passed to `hyperframes render --variables-file`.
- `POST /snapshots {composition_dir, at: [seconds…], output_dir, variables?}` → PNG paths (`<output_dir>/at-<s>s.png`).
  The snapshot CLI has no `--variables`, so the service mirrors the folder (hard links) into `renders/.staging/<uuid>/`,
  injects `window.__hfVariables` (what `render --variables` sets) at the top of `index.html`, and removes the copy after.
  Snapshots always open `index.html`.

## Rendering notes (measured on the arm64 Mac, smoke fixture)

- With `workers = 1` HyperFrames streams frames straight into FFmpeg (`streaming-encode gate … enabled: true`).
  With 2 or more workers that gate is off (`reason: multi_worker`) and frames go to disk before encoding: watch the free
  disk space for long videos and prefer 1 worker for 20–40 min renders until T14 measures it.
- `quality: draft` encodes H.264 Constrained Baseline; `delivery` (and `high`) encodes H.264 High, as decision 75 asks.
