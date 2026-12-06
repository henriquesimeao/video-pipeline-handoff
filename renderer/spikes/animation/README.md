# T21 — Animation spike: three.js and Lottie in HyperFrames

Owner request of 06/12/2026 (decisions 70, 106). A spike only: nothing here is in the template catalog, the service
or Laravel. Measured on 06/12/2026 on the Mac (arm64, Docker with 11 CPUs / 12 GB), renderer image as on `main`
(HyperFrames 0.10.15, chrome-headless-shell, FFmpeg 8).

## Files

| Path | What |
|---|---|
| `libs.lock.json` | pinned versions, sha256 of each npm tarball and of each file copied out of it |
| `fetch-libs.sh` | `npm pack` of the pinned versions inside the renderer image, sha256 checks, copy into `<composition>/lib/` (gitignored) |
| `elevator_3d/index.html`, `elevator_3d/elevator.mjs` | three.js composition, variants `full` and `lite` |
| `lottie_explainer/index.html`, `lottie_explainer/assets/gear-pulley.json` | dotLottie composition; the Lottie JSON is hand-written (Bodymovin 5.7 format) |
| `run.mjs` | lint + render with the service's own `renderArgs()` + measurements; `compare` for per-frame `framemd5`; `--snapshot` for stills |

Libraries: `three` **0.187.0** (MIT; the npm package ships no `.min.js`, so `build/three.module.js` + `build/three.core.js`
are used) and `@lottiefiles/dotlottie-web` **0.83.2** (MIT; `dist/index.js` + `dist/dotlottie-player.wasm`). Both with
their LICENSE. Nothing is loaded from a CDN: the compositions import `./lib/…` only.

## How to run

The renderer container mounts `renderer/` read-only and does not see the repository root, and this environment does
not allow extra `-v` mounts on `docker compose run`. So files written by the renderer go to the media volume first and
the `app` container (which mounts the checkout read-write) copies them into place:

```sh
# 1. libraries (verified, staged on the media volume, then copied into <composition>/lib/)
docker compose run --rm --no-deps renderer sh spikes/animation/fetch-libs.sh
docker compose run --rm --no-deps app cp -R storage/app/spikes/animation/libs/. renderer/spikes/animation/

# 2. renders (each well under 1 min), stills and the frame comparison
docker compose run --rm --no-deps renderer node spikes/animation/run.mjs elevator_3d full --tag=run1
docker compose run --rm --no-deps renderer node spikes/animation/run.mjs elevator_3d full --tag=run2
docker compose run --rm --no-deps renderer node spikes/animation/run.mjs compare elevator_3d-full.run1 elevator_3d-full.run2
docker compose run --rm --no-deps renderer node spikes/animation/run.mjs elevator_3d lite --snapshot=2,5.6,9.5

# 3. outputs to the repository root (gitignored spikes/)
docker compose run --rm --no-deps app cp -R storage/app/spikes/animation/. spikes/animation/
```

With a writable mount of the spike folder (`-v "$PWD/renderer/spikes/animation:/srv/renderer/spikes/animation"`),
`fetch-libs.sh` writes straight into `lib/` and step 1's copy is not needed. `run.mjs` re-checks every `lib/` file
against `libs.lock.json` before each render, so a wrong copy never renders.

`run.mjs` stages a composition like the service stages a scene (folder + `_shared/` from the templates + the image's
GSAP as `_vendor/gsap.min.js`), runs `hyperframes lint --json`, then renders with `renderArgs()` from `lib/args.mjs`
and the values Laravel sends for scenes: `--fps=30 --workers=1 --no-browser-gpu --quality=high --video-bitrate=20M`,
environment `HYPERFRAMES_RENDER_LOCK=off` and the extract cache in the work folder. While it renders it samples, every
200 ms, VmRSS and PSS of every process below it in `/proc` (CLI, Chrome and helpers, FFmpeg) and reads the container's
cgroup `memory.peak` at the end. It writes `<name>.mp4`, `<name>.framemd5` and `<name>.json`.

## Results

10 s, 1920×1080, 30 fps, 300 frames, H.264 High `yuv420p` for every render (ffprobe, `-count_packets`). Lint:
0 errors, 0 warnings for both compositions.

| Composition / variant | Wall time (run 1 / run 2) | s per video second | Peak RSS, sum of processes | Peak PSS | cgroup peak | Two renders frame-identical | Size |
|---|---|---|---|---|---|---|---|
| `elevator_3d` `full` (MSAA 4×, PCF shadows 2048²) | 22.82 s / 22.31 s | **2.28 / 2.23** | 1592 / 1594 MB | 1230 / 1232 MB | 1138 / 1127 MB | yes (300/300 `framemd5`) | 24 688 178 B |
| `elevator_3d` `lite` (no AA, no shadows) | 19.33 s / 18.59 s | **1.93 / 1.86** | 1484 / 1478 MB | 1122 / 1115 MB | 1024 / 1025 MB | yes (300/300) | 24 599 069 B |
| `lottie_explainer` | 17.28 s / 16.87 s | **1.73 / 1.69** | 1349 / 1334 MB | 996 / 981 MB | 887 / 876 MB | yes (300/300) | 23 174 410 B |

Reference: the current templates render at ~1.6–2 s per video second (decision 106). Sizes are set by the 20M
intermediate bitrate, so they say nothing about the content. The RSS sum counts shared pages once per process (upper
bound); PSS splits them. The memory of the current templates was not measured in this spike, so there is no baseline
for those columns.

WebGL, logged once by the composition (`WEBGL_debug_renderer_info`):
`ANGLE (Google, Vulkan 1.3.0 (SwiftShader Device (LLVM 10.0.0) (0x0000C0DE)), SwiftShader driver)`, WebGL 2.0
(OpenGL ES 3.0 Chromium); `full` got `antialias: true, samples: 4`, `lite` `antialias: false, samples: 0`.
HyperFrames reported "screenshot capture · software gpu" for every render.

Console, same in both runs of each composition, no errors:
- `elevator_3d`: `THREE.WebGLRenderer: KHR_parallel_shader_compile extension not supported.` (SwiftShader lacks it;
  `compileAsync` still resolves) and `GPU stall due to ReadPixels` (×4, then muted; caused by the one-pixel read-back
  after each draw, see below).
- `lottie_explainer`: `WebAssembly.instantiateStreaming failed because your server does not serve Wasm with
  application/wasm MIME type`. The HyperFrames file server sends another MIME type for `.wasm`; dotLottie falls back to
  `WebAssembly.instantiate`, once per page load. Harmless here.

## What the numbers say

3D is not slow at this size. The floor is the per-frame page screenshot that every HyperFrames render pays
(lottie ≈ the current templates, ~1.7 s/s). SwiftShader adds ~0.2 s/s for the `lite` scene and ~0.55 s/s for `full`.
The difference between `full` and `lite` (~0.35 s/s, ~110 MB PSS) is the 4× MSAA buffer and the 2048² shadow map
drawn in software on every frame. The scene is small: ~60 meshes, MeshStandardMaterial, one shadow-casting light,
8 rope tubes rebuilt per frame, 144 spark points. A heavier scene (models with many triangles, several shadow lights,
post-processing) costs fill rate on the CPU and would scale from here. Path tracing is a different league (75× raster
in the HyperFrames docs) and was not tried.

Not measured: whether dropping the per-frame `gl.readPixels` (added to make sure the software GPU finished before the
capture, as `path-tracing.md` advises for setup) changes the time or breaks the identical frames.

## Determinism: how it was achieved

- 3D: every pose (car fall and braking, wedge clamp, rope break and recoil, sparks, camera orbit and shake) is a pure
  function of the seek time, drawn in the `hf-seek` listener. No animation loop, clock or timers. `Math.random` is
  seeded (mulberry32) while the scene is built; the sparks and the concrete texture use their own seeded PRNG.
  Setup is behind `window.__hf.buildReady['elevator_3d']`: build, `compileAsync` twice (the broken ropes and sparks
  exist only after 5 s, so their programs are compiled during setup, not inside a seek), one throwaway draw.
  `preserveDrawingBuffer: true`. The HTML labels follow the projected 3D points (`transform` written on each seek) and
  GSAP only animates elements inside them, so the two never animate the same property.
- Lottie: HyperFrames drives the dotLottie instance through `window.__hfLottie` (`setFrame` from the seek time);
  `autoplay: false`, `loop: false`, `freezeOnOffscreen: false`, `devicePixelRatio: 1`. The load (JSON fetch and WASM
  compile) is a `buildReady` promise.

## What a catalog template would need

**three.js.** A 3D scene is code, not parameters: each new subject (elevator, engine, bridge) needs its own modelling,
motion and camera framing, checked by eye (the first framing hid the wedges behind the lower third). Options:
- per-subject templates (`elevator_brake_3d` with params such as `labels[]`, `snap_at`, `camera`), written like this
  spike, one per recurring theme of a channel;
- a generic `model_3d` template with a glTF asset and keyframed camera/labels in `params`: needs `GLTFLoader` from
  `three/addons` (more vendored files), a place to store models (new asset catalogue: a table or channel media, a
  decision for the owner) and a schema for camera paths and label anchors.

Either way: pin and vendor `three` like here (fetch script + sha256 in the image build, not at render time), keep the
`hf-seek` + `buildReady` contract, and add the per-frame determinism check (`framemd5` of two renders) to the template
tests. Expect ~2.0–2.3 s per video second at 1080p in software, so a 30-min video with some 3D scenes stays close to
the current estimate.

**Lottie.** Fits the catalog well as one generic template: `lottie` with params `animation` (a `.json`/`.lottie`
asset), optional `title`, and the common variables. It needs a store for Lottie files (same asset decision as above)
and a rule for the animation length versus the scene length (loop, hold the last frame, or stretch). Authoring Lottie
by hand is slow: this 5-layer file took explicit geometry maths; real use means exporting from After Effects or
LottieFiles, which brings licensing questions per file.

**Remotion parity (decision 102).**
- `@remotion/three` (React Three Fiber, `ThreeCanvas`, frame from `useCurrentFrame()`): the motion functions here are
  plain JS and could be shared, but the scene graph has to be rewritten in R3F, and the labels follow a projection
  done inside React. Chrome in the Remotion engine also draws WebGL with SwiftShader, so similar cost is expected (not
  measured). Moderate effort per 3D template.
- `@remotion/lottie` plays with `lottie-web` (SVG/canvas renderer), not dotLottie's ThorVG: the two engines would
  rasterize the same file differently, so pixel parity is not guaranteed. Using `dotlottie-web` in Remotion behind
  `delayRender` keeps one rasterizer but is custom work. Low to moderate effort.
- Each adds packages to the renderer image (owner approval, lockfile, bundle rebuild).

## Problems found

1. The renderer container cannot write to the checkout (read-only mount, repository root not mounted); outputs go
   through the media volume and an `app` copy. Fine for a spike; a real template would vendor the libraries in the
   image build instead.
2. `.wasm` is served without `application/wasm` by HyperFrames (warning, slower WASM compile once per load).
3. `three` 0.187.0 has no minified ESM build on npm; the non-minified files (2.1 MB together) load locally without
   issue.
4. `hyperframes snapshot` does not print the page console, so the WebGL string only appears in renders.
5. SwiftShader has no `KHR_parallel_shader_compile`: shader compiles are synchronous. Setup stayed well under the 45 s
   player-ready limit here; a scene with many materials could hit it (`--player-ready-timeout` is not among the
   service's arguments today).
6. A spike leftover on the shared media volume: `storage/app/spikes/animation/` (renders, stills, staged libraries,
   ~140 MB). Remove it with
   `docker compose run --rm --no-deps app rm -r storage/app/spikes/animation` when no longer needed.
