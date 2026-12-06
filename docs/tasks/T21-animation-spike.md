# T21 — Animation spike: three.js and Lottie in HyperFrames

Phase 3 improvement, before Phase 5 (owner request 06/12/2026; decisions 70, 106). **Kiro: `claude-opus-5.5`, effort `high`**
(decision 103: new libraries, WebGL in a GPU-less container, frame-exact determinism). Worktree `t21` (agent `laravel-dev-worktree`),
from `main`. **No PHP, nothing in the template catalog**: touch only `renderer/spikes/animation/**` and add `/renderer/spikes/animation/**/lib/`
to `.gitignore`. Allowed: `docker compose build renderer`, `docker compose run --rm --no-deps renderer …`; every command under ~8 minutes.

Read first: `hyperframes/dist/skills/hyperframes/references/runtimes.md` and `path-tracing.md` (inside the image, under
`/opt/renderer-modules/node_modules/hyperframes`), `renderer/templates/hyperframes/README.md`, `renderer/lib/args.mjs` (Chrome flags,
`--no-browser-gpu` = software GL), `renderer/templates/hyperframes/_shared/`.

## Libraries (approved by the owner for this spike)
- `three` (latest stable; ESM `three.module.min.js`, plus `addons` only if needed) and `@lottiefiles/dotlottie-web` (latest stable;
  `dist/index.js` + `dist/dotlottie-player.wasm`, as in runtimes.md).
- `renderer/spikes/animation/fetch-libs.sh`: downloads the pinned versions with `npm pack` inside the renderer container, checks the
  sha256 written in `libs.lock.json`, copies the files and their LICENSE into each composition's `lib/` (gitignored). No CDN at render time.

## Compositions (1920×1080, 30 fps, 10 s each, look from `_shared`)
1. `elevator_3d` (three.js, `hf-seek` protocol; heavy setup behind `window.__hf.buildReady`): procedural shaft — car, hoist cables,
   counterweight, guide rails, safety-brake wedges; slow camera orbit; at 5 s a cable snaps, the car drops ~0.4 m and the wedges clamp the
   rails (eased, derived from `t` alone, seeded PRNG if any randomness). HTML labels (English: Car, Hoist cable, Counterweight, Guide rail,
   Safety brake) animated with GSAP, tracking the projected 3D points. Variants: `full` (antialias + shadows) and `lite` (no shadows, no AA).
2. `lottie_explainer` (dotLottie): a hand-made Lottie JSON (Bodymovin format, written by you — no third-party asset) of a simple animated
   gear/pulley pair, over a `_shared` background with a title and a GSAP lower third.

## Runner and measurements
`renderer/spikes/animation/run.mjs <composition> [variant]`: lints with `hyperframes lint`, renders with the **same arguments** the service
uses (import from `lib/args.mjs`, do not copy), writes `spikes/animation/<composition>-<variant>.mp4` (repo root, gitignored) and prints
JSON: wall time, seconds per video second, frames, peak RSS of the process group (sample `/proc`), output size.
Measure for each composition/variant: 2 renders in a row → per-frame `ffmpeg -f framemd5` identical or not (if not: first differing frame
and why); WebGL renderer string (`WEBGL_debug_renderer_info`) logged once; any console errors.

## Report (`renderer/spikes/animation/README.md`, also as your final answer)
Table per composition/variant: s per video second (compare with ~1.6–2 s of the current templates), peak RSS, identical frames yes/no,
size. Plus: what made 3D slow (if it is), what would be needed to make it a catalog template (params, assets, Remotion parity cost with
`@remotion/three`/`@remotion/lottie`), and problems found. Real output only.

Acceptance: `fetch-libs.sh` reproducible (sha256 checked); both compositions lint clean; renders exist and play; `node --test` in
`renderer/` still green (nothing outside the spike changed). Do not commit.
