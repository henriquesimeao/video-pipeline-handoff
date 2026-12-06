# T22b — Renderer: `lottie` template (HyperFrames)

Decision 107. **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: new library in production, frame-exact timing). Worktree `t22b`
(agent `laravel-dev-worktree`), from `main`. **Runs in parallel with T22a**: touch only `renderer/**`, `docker/renderer/**`. No PHP.
Allowed: `docker compose build renderer`, `docker compose run --rm --no-deps renderer …`; every command under ~8 minutes.
Read: `renderer/spikes/animation/` (T21: what worked, `lottie_explainer`), `renderer/templates/hyperframes/README.md`, `lib/composition.mjs`
(`_vendor`), `lib/templates.mjs`, `lib/args.mjs` (`REMOTION_TEMPLATES`), the HyperFrames `runtimes.md` (dotLottie setup, `__hfLottie`).

## Library
`@lottiefiles/dotlottie-web` pinned (same version as the T21 lock) in `renderer/package.json`/lock; the image copies `dist/index.js` and
`dist/dotlottie-player.wasm` to `/opt/renderer-vendor/dotlottie/` at build (sha256 checked against a lock file, like T21). The service writes
them into each composition's `_vendor/dotlottie/` together with GSAP (same `installVendor` rules: refuse an existing `_vendor` that is not
ours, overwrite). `/health` adds `dotlottie` = the pinned version (Laravel hashes it; null when the files are missing).

## Template `lottie/landscape/index.html`
Variables (contract with T22a): common ones + `animation` (`media/animation.json` or `media/animation.lottie`), `animation_frames` (int ≥ 1),
`animation_fps` (number > 0), `loopable` (bool), `layout` (`full` | `right`). Muted, `_shared` look, fades, `on_screen_text` lower third.
- `full`: animation centred, contain-fit in the area above the lower third (the lower third never covers it — T21 lesson).
  `right`: animation contain-fit in the right half, the on-screen text as a title on the left (like the T21 Lottie).
- Fit (frames of the scene `n` = root `data-duration` × 30; animation length `a = animation_frames / animation_fps`, scene `s`):
  - `loopable` → frame = `(t × animation_fps) mod animation_frames` (whole loop, natural speed);
  - else `rate = a / s`: `0.8 ≤ rate ≤ 1.25` → stretched to fill the scene exactly; `rate > 1.25` → natural speed, cut at the scene end;
    `rate < 0.8` → played at 0.8× then the last frame held.
  Implement as a pure function in `lib/lottie-fit.mjs` used by the page (copied into `_shared` or inlined at build — your choice, document it)
  and by the unit tests. Frame = a function of `t` alone (`hf-seek`/`__hfLottie` per runtimes.md), never the player's clock.
- Add `lottie` to `TEMPLATE_KEYS`, the lint run and the static tests; **not** to `REMOTION_TEMPLATES` (decision 107).
- `.wasm` MIME warning seen in T21: fix if the service controls it, else document.

## Tests
Unit: fit maths (loop, stretch at 0.8/1.0/1.25 boundaries, cut, hold; 23.976/25/29.97/60 fps animations). Integration (in pieces): render
`lottie` with a generated Lottie JSON (60 frames at 30 fps — reuse/derive from T21's hand-made file) into 1.5 s (hold), 2.4 s (stretch), 1 s
(cut), 5 s `loopable` scenes, both layouts → exact frame count, 1920×1080, no audio, frames change, two renders frame-identical
(`framemd5`); a `.lottie` (dotLottie zip) input; a mixed `/assemblies` with a `lottie` scene; `_vendor/dotlottie` refused when it is a
symlink/foreign folder; `/health.dotlottie`.

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean.
Do not commit. Short report per section with real output and render seconds per video second.
