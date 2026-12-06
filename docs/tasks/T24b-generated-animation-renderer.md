# T24b — Renderer: `generated_animation` (HTML written by Claude)

Decision 110. **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: runs AI-written code — security; new vendored library).
Worktree `t23b` (agent `laravel-dev-worktree`), from `main`. **Runs in parallel with T24a**: touch only `renderer/**`, `docker/renderer/**`.
Allowed: `docker compose build renderer`, `docker compose run --rm --no-deps renderer …`; every command under ~8 minutes.
Read: `templates/hyperframes/README.md`, the `lottie` template (T22b/T22d: `lottie-guard.js`, `_vendor/dotlottie`, buildReady rules),
`lib/composition.mjs`, `lib/vendor.mjs`, `bin/install-vendor.mjs`, `renderer/spikes/animation/` (T21 three.js setup), HyperFrames
`runtimes.md`.

## Contract with T24a (Laravel)
- Template key `generated_animation` (HyperFrames only; not in `REMOTION_TEMPLATES`). Folder `templates/hyperframes/generated_animation/landscape/`
  holds **no index.html**: only `guard.js` (the network guard, generalised from `lottie-guard.js`: same-origin only for `fetch`, XHR,
  `WebAssembly.*Streaming`, `import()` of non-same-origin, `WebSocket`, `EventSource`, `navigator.sendBeacon`, `<img>/<link>/<script>` with
  absolute URLs via a `MutationObserver` + CSP meta is not possible after load → also add `<meta http-equiv="Content-Security-Policy">`
  requirement below) and `README.md`. Laravel writes the scene folder: `_shared/`, `guard.js`, and the generated `index.html` (root
  `data-duration` set as for every template).
- **Required shape of the generated `index.html`, checked by the service at submit, `/lint` and `/snapshots` (422 `invalid_composition`,
  message naming the rule)**: ≤ 200 KB; first element of `<head>` is
  `<meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:">`
  (exact string, define it once in `lib/`), then `<script src="guard.js"></script>`; no `http:`/`https:`/`//` URL anywhere; scripts only
  inline or from `_vendor/`, `_shared/`, `guard.js`; exactly one root `data-duration`; no other files besides those Laravel writes
  (`index.html`, `guard.js`, `_shared/`, optional `media/`).
- The service writes `_vendor/` for these pages: GSAP (as today) + three.js (`_vendor/three/three.module.js`, `three.core.js`, LICENSE),
  pinned to the T21 version, sha256-checked at image build (`vendor.lock.json`), same `installVendor` rules (temp + rename, refuse foreign).
  `/health` adds `three` (version or null). Generated pages import three with `import * as THREE from './_vendor/three/three.module.js'`.
- New `POST /lint {composition_dir}` (token, confined, no symlinks): runs the shape checks + `hyperframes lint` on a staged copy with
  `_vendor` installed; 200 `{ok, errors: [{rule, message, line?}], warnings: [...]}`; synchronous, shares the snapshot concurrency slots
  (503 + Retry-After). `/snapshots` and `/renders` accept `generated_animation` compositions.
- Render failures from the page (`buildReady` rejected, guard hit, console errors at load) fail the job with the page's message (first
  2 000 chars) so T24a can send it back to Claude.

## Tests
Shape checks (each rule refused, the good shape accepted); guard (fetch/XHR/WebSocket/import()/img absolute URL blocked in real Chrome →
job failed with message); CSP meta present blocks an inline `<img src="https://…">` request; `/lint` good/bad page; a hand-written
GSAP + SVG page and a three.js page (small scene from T21) render: exact frames, two renders frame-identical (`framemd5`); `/snapshots`
on a generated page; `/health.three`; `_vendor/three` refusals; `generated_animation` refused for Remotion.

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean. Do not
commit. Short report with real output, the exact contract for T24a, and render seconds per video second for both sample pages.

> Renumerada em 06/12/2026: era T23a/T23b/T23c e decisão 108 (colidia com a T23 e as decisões 108–109 do lip-sync). Os worktrees continuam `t23a`/`t23b`.
