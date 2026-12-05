# T11 — Renderer service (HyperFrames) and its Laravel client

Phase 3. Worktree `t11` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t11`). Read decisions 16, 67, 70, 75, 79.
**Runs in parallel with T12 and T13.** Touch only `docker/renderer/**`, `renderer/**`, `compose.yaml` (add the service only),
`app/Domain/Render/**`, `app/Console/Commands/RenderSmokeCommand.php`, `config/services.php` (add `renderer` only), `.env.example`, tests.
You may run `docker compose build renderer` and `docker compose run --rm --no-deps renderer <cmd>` (steering, parallel mode).
No PHP packages. Node side: only `hyperframes` (pinned) and Node built-ins — no web framework.

## Facts (checked 05/12/2026)

- `heygen-com/hyperframes`, npm `hyperframes` **0.10.15**, Apache-2.0, Node ≥ 22.19, FFmpeg required.
- Official `packages/cli/src/docker/Dockerfile.render`: `FROM node:22.23.5-bookworm-slim`; fonts (`fonts-noto-*`, `fonts-liberation`…);
  static FFmpeg BtbN `n8.0.1` pinned by SHA-256 per arch; on **arm64** `playwright-core@1.61.1` installs `chromium-headless-shell`
  (Debian's unpinned Chromium crashed on Apple Silicon — issue #2039, fixed in PR #2040); `npm install -g hyperframes@<version>`.
  Reproduce it (copy the relevant steps; do not download it at build time).
- Composition: `index.html`, root `data-composition-id`, `data-width/height`, clips with `data-start`, `data-duration`,
  `data-track-index`; `<audio … data-volume>`; paused GSAP timeline registered in `window.__timelines[<id>]`.
  Variables: declared in `<html data-composition-variables='[…]'>`, read with `window.__hyperframes.getVariables()`, passed with
  `--variables '<json>'` or `--variables-file`.
- Render: `hyperframes render --output <file> --composition index.html --fps 30 --quality … --workers N --video-bitrate 8M`;
  stills: `hyperframes snapshot --at <s,…> --output <dir>`. Raw frames can cost ~25 GB/min at 1080p if not streamed: keep the
  Linux + bundled headless shell path (streams to FFmpeg).

## 1. Image and service

- `docker/renderer/Dockerfile` (multi-arch, pinned versions as above, `HYPERFRAMES_VERSION=0.10.15`), non-root user with the same UID as
  the `app` image (media volume permissions), `WORKDIR /srv/renderer`, copies `renderer/`.
- `compose.yaml` service `renderer`: build from it; volume `media` at `/var/www/html/storage/app` (same path as `app`); env
  `MEDIA_ROOT=/var/www/html/storage/app/private`, `RENDERER_TOKEN` (from `.env`, required `:?`), `RENDER_CONCURRENCY` (default 1),
  `RENDER_WORKERS` (default 1, decisão 86); no host port; healthcheck on `/health`; `restart: unless-stopped`.

## 2. HTTP API (`renderer/server.mjs`, Node built-ins only)

All requests need header `X-Renderer-Token`; every path in a request is **relative to `MEDIA_ROOT`**, normalised, and refused when it
escapes it (`..`, absolute, symlink outside). JSON in/out, body max 1 MB.
- `GET /health` → `{ok, hyperframes, ffmpeg, chromium}` versions (no token needed).
- `POST /renders` `{id, composition_dir, composition?, output, fps?, quality?, workers?, video_bitrate?, variables?}` → 202. Jobs run
  in an in-memory FIFO with `RENDER_CONCURRENCY`; `id` is idempotent (same id → current status).
- `GET /renders/{id}` → `{id, status: queued|running|done|failed, progress?, output?, duration_ms?, error?, log_tail}`. Status is also
  persisted in `MEDIA_ROOT/renders/<id>/status.json`, so it survives a restart (a job `running` at restart becomes `failed`
  "interrompido").
- `POST /snapshots` `{composition_dir, composition?, at: [seconds…], output_dir, variables?}` → runs synchronously, returns the PNG paths.
- `POST /ffmpeg` `{args: [...]}` is **not** allowed; any FFmpeg use comes later as dedicated endpoints (T14).
- Child processes via `spawn` with an argument array (never a shell), timeouts, kill on cancel; stderr tail kept (last 50 lines).
- Tests with `node --test` (built-in): path escapes, token, idempotent ids, status persistence, argument building (no shell).

## 3. Smoke composition and Laravel client

- `renderer/fixtures/smoke/index.html`: 3 s, 1920×1080, a title from a variable animated with GSAP, a coloured background.
- `renderer/templates/hyperframes/README.md`: the template contract for T14 (one folder per `templates.key`, `index.html` reading
  variables, fixed 1920×1080 and 1080×1920 variants, no network access — all assets local).
- `config/services.php` `renderer`: `url` (`http://renderer:8080`), `token`, `timeout`. `.env.example`: `RENDERER_TOKEN=` with a note.
- `App\Domain\Render\RendererClient`: `health()`, `submit(RenderRequest)`, `status(string $id)`, `snapshot(...)`; typed exceptions;
  token never in messages. Tests with `Http::fake` + `preventStrayRequests`.
- `php artisan pipeline:render-smoke`: copies the fixture to `MEDIA_ROOT/renders/smoke-<ts>/`, submits, polls until done (timeout),
  prints the output path, size and duration and a `docker compose cp` line.

## Acceptance criteria (from the worktree)

1. `docker compose build renderer` works on this Mac (arm64); `docker compose run --rm --no-deps renderer node --test` green;
   `docker compose run --rm --no-deps renderer hyperframes render …` renders the smoke fixture to an MP4 (paste ffprobe output:
   1920×1080, 30 fps, ~3 s).
2. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t11 app ./vendor/bin/pest` green; Pint; Larastan.
3. Report: image size, build time, smoke render time, and how the orchestrator starts the service.
