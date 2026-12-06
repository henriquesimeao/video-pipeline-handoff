# T16d — T16a review fixes (Remotion engine)

Same worktree `t16a` (uncommitted T16a changes are there), same file limits as T16a. Laravel (already on `main`, T16c) treats Remotion as
available only when `/health` has non-null `remotion` and `remotion_bundle`; keep that.

- **H1** `/health`: `ok` and 200/503 depend only on the HyperFrames tools (`hyperframes`, `ffmpeg`, `chromium`). Remotion is reported
  apart: `remotion`, `remotion_bundle` (null when unavailable) and `remotion_ok` (bool) + `remotion_problem` (string|null). Submit keeps
  503 `engine_unavailable`. README updated.
- **M1 + M4** Child env `TMPDIR=<job workDir>` so Chrome's profile and Remotion's temporaries live under the job folder (removed by the
  existing cleanup and `recover()`). The child prints the browser pid; after the child ends (any path), the parent SIGKILLs that pid's group
  if alive, and scans `/proc/*/cmdline` for the work folder as a fallback. Verify first whether Remotion launches Chrome `detached`
  (`grep -n detached …/@remotion/renderer/dist/browser/*.js`) and state it in the report.
- **M2** During a real Remotion render, list LISTEN sockets (`/proc/net/tcp`, `/proc/net/tcp6`). Every socket other than the service port
  must be on 127.0.0.1/::1. If Remotion's own server binds all interfaces, use its host option if 4.0.548 has one; otherwise report it (do not
  change the compose networks — the orchestrator decides).
- **M3** Parity against the HTML templates: run each HTML template's inline script in `vm` with a recording `gsap.timeline()` stub and the
  real `SceneKit`, and compare `(target, props from/to, position, duration, ease)` with `SCENES[key]` for the same variables. Generate
  `remotion/src/templates.css` in `build.mjs` from the HTML `<style>` blocks (scoped) instead of a hand copy, with a test that the
  generated file matches.
- **L1** Service output check also requires `fps`, 1920×1080, `yuv420p` and no audio stream.
- **L2** Child: `lstat` refuses `media` as a symlink and requires `realpath(media)` inside `realpath(composition_dir)`.
- **L3** `remotion-job.json` written inside `work/` (or removed by `recover()`).
- **L4** README wording (hash computed on first `/health`); the bundle stage builds twice and asserts the hashes are equal.
- **L5** `/health` adds `remotion_bundle_stale: true` when the bundle's `source_sha256` differs from the mounted sources (log a warning).
- **L6** README timing table states the capture format and x264 preset of both engines.
- **L7** README documents that a missing media file fails a Remotion render (HyperFrames renders without it).

Tests: the reviewer's list — real timeout/cancel leaves no Chrome process and no temp files (status failed), shutdown during a render →
interrupted with the same cleanup; listening sockets during a render; mixed `/assemblies` picture check (SSIM of a Remotion-segment frame vs
the scene frame, clean decode); determinism (same scene twice → same `framemd5`); media symlink cases; `/health` with Remotion broken and
HyperFrames healthy → 200 `ok: true`, `remotion_ok: false`; fake-ffprobe output checks (fps, size, pix_fmt, audio) → failed; `recover()`
cleanup; tween/CSS parity.

Acceptance: `docker compose build renderer`; `node --test` green **5 runs in a row** (paste the 5 summaries); integration files green (run
them in pieces under ~8 minutes per command). Do not commit. Short report per item with real output.
