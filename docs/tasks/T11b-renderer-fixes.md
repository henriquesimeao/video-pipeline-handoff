# T11b — Renderer service: review fixes

Phase 3. Worktree `t11` (branch `t11`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t11`). Same allowed paths as T11
(`docker/renderer/**`, `renderer/**`, `compose.yaml` renderer service only, `app/Domain/Render/**`, `RenderSmokeCommand.php`,
`config/services.php` renderer key, `.env.example`, tests) plus `docs/tasks/T11-renderer-service.md` (only the workers default line).
Read decision 86. No PHP packages; Node side only `hyperframes` (pinned) and built-ins.

## High
- **H1 (decision 86):** `RENDER_WORKERS` default 1 everywhere (config, compose, `.env.example`, test helpers, template README, T11 spec).
  The service refuses `workers > 1` (422, pt_BR-free English message is fine) when the composition root `data-duration` is missing or
  > 120 s. Before each render and snapshot, check free space on `MEDIA_ROOT` (`fs.statfs`) and on the temp dir; below
  `RENDER_MIN_FREE_GB` (default 10) → job `failed` with a clear error (render) / 507 (snapshot).

## Medium
- **M1 status writes:** serialise each job's writes on one promise chain; random temp name (`randomUUID()`); write the final state to
  disk first, then update memory; set `lastPersist` when a write starts. Make the old flaky test (`server.test.mjs:84`) deterministic
  and add a test with concurrent progress writes + final state.
- **M2:** snapshot semaphore `SNAPSHOT_CONCURRENCY` (default 1) shared with renders' Chrome budget: when full → 503 + `Retry-After`.
  Cancel the snapshot when the client disconnects.
- **M3:** `init: true` on the compose service; on timeout/cancel, SIGKILL the whole process group in `finish` (ignore ESRCH) instead of
  clearing the timer; kill the group after a normal exit too. Test with a fake grandchild that ignores SIGTERM.
- **M4 pinning:** `renderer/package.json` depends on `hyperframes@0.10.15` with a committed `package-lock.json`; the image runs
  `npm ci --omit=dev` into `/opt/hyperframes` (bin on PATH) instead of `npm install -g`. Pin `@puppeteer/browsers@<exact>` on amd64.
  Pin the base image by digest (`node:22.23.5-bookworm-slim@sha256:…`; get it with `docker buildx imagetools inspect` if allowed, else
  leave a `TODO(digest)` comment and say so). If you cannot generate the lockfile with the allowed commands, write `package.json` and
  report the exact command for the orchestrator to run. Document the unchecked headless-shell download as an accepted risk.
- **M5:** nothing in code (the orchestrator adds `RENDERER_TOKEN` to `.env` files and the README at merge).

## Low
- L1 `/health` → 503 when `ok` is false; cache a missing-tool result for 60 s.
- L2 `server.requestTimeout` 60 s; `req.destroy()` after 413 on chunked bodies.
- L3 strip `RENDERER_TOKEN` from child env; refuse a `composition_dir` containing symlinks (lstat walk) before render.
- L4 refuse path segments starting with `-`; pass `--composition=<value>` style where the CLI accepts it.
- L5 render into `renders/<id>/` work dir and rename into the output; unlink/refuse a pre-existing symlink at any target name.
- L6 reject `__proto__`/`constructor`/`prototype` keys in variables; inject at a marker or after comments are skipped (test a `<head>`
  inside a comment).
- L7 drop `request` from finished jobs in memory (serve finished jobs from `status.json`). L8 persist before inserting into the map
  (or remove on failure).
- L9 service state in a reserved folder `renders/.service/<id>/` (status, variables); refuse request paths under `renders/.service` and
  `renders/.staging`; smoke command uses `renders/<id>/composition`; on startup clean `.staging` and partial MP4s of interrupted jobs.
- L10 `server.close()` before draining the queue; `stop_grace_period: 30s`.
- L11 note only (T14 applies decision 75 in the final FFmpeg encode); default `quality` to `delivery` in `RenderRequest`.
- L12 confirm whether HyperFrames passes `--disable-dev-shm-usage`; if not, `shm_size: 1gb`. Report which.
- L13 `RenderStatus::$created` (true on 202, false on 200).

## Missing tests (add)
The list in the review: final status after concurrent writes; persist failure on submit; snapshot limit + disconnect; staging cleanup
when a snapshot with variables fails; timeout kills the group (grandchild); `recover()` cleans partials and staging; symlink in the
composition dir; symlink at a target name; 413 on chunked body; `/health` with a missing tool; composition starting with `-`;
`__proto__` and commented `<head>`; PHP: token absent from `getTraceAsString()` on 5xx/422, `submit` of a known id (200), HTML 502 body.

## Acceptance
`docker compose build renderer` OK; `docker compose run --rm --no-deps renderer node --test` green **10 runs in a row** (loop it);
smoke render still 1920×1080 30 fps H.264 High; pest with `-e DB_DATABASE=video_pipeline_testing_t11`; Pint; Larastan — paste the
real output of all of them. Do not commit.
