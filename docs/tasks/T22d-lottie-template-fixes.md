# T22d — T22b review fixes (renderer `lottie`)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t22b` (uncommitted T22b changes
there), same file limits as T22b. Every command under ~8 minutes.

- **L2 no network (confirmed)**: `/opt/renderer-vendor/dotlottie/index.js` contains CDN fallbacks
  (`cdn.jsdelivr.net`, `unpkg.com` …`dotlottie-player.wasm`). The `lottie` page installs, **before** importing the library, a guard that makes
  `fetch`, `XMLHttpRequest` and `WebAssembly.instantiateStreaming/compileStreaming` reject any URL that is not same-origin; a rejected WASM
  load must reject `buildReady` so the render **fails** (never a `done` scene with an empty stage, never a network fetch). Test: a page whose
  local `.wasm` is missing/corrupt → render fails with a clear error and no request leaves the container (assert the guard was hit).
  If HyperFrames lets the service pass Chrome flags, also document whether `--host-resolver-rules` could block outbound for all
  templates (do not change other templates in this task).
- **L1**: when `animation_frames` differs from the player's `totalFrames` or `animation_fps` differs from its frame rate (beyond 0.001),
  reject `buildReady` (render fails with a message naming both values) instead of warning.
- **L3**: `installVendor` copies each dotLottie file to a temp name in the same folder and renames it (keep the hard-link protection).
- **L4**: keep the 240 fps cap; document it in the README contract (T22a enforces the same cap at upload).
- **L5**: integration tolerance 0.6 frames.

Missing tests: animation with `ip ≠ 0` (fit counts from `ip`, `animation_frames = op − ip`); broken/unloadable animation file through a real
render → job failed; frames/fps mismatch → job failed.

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean. Do not
commit. Short report per item with real output.
