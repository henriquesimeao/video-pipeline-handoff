import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/** The Remotion child process script (`bin/remotion-render.mjs`). */
export const REMOTION_CHILD = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'bin', 'remotion-render.mjs');

/**
 * Service configuration from the environment (compose.yaml sets these).
 *
 * MEDIA_ROOT            every path of a request is relative to it (default /var/www/html/storage/app/private)
 * RENDERER_TOKEN        shared secret for X-Renderer-Token (required, never logged, never passed to children)
 * RENDERER_PORT         HTTP port inside the container (default 8080; no host port)
 * RENDER_CONCURRENCY    renders running at once (default 1)
 * RENDER_WORKERS        default `--workers` of a render (default 1, decision 86: with 2+ workers HyperFrames
 *                       stops streaming frames into FFmpeg and writes them to disk, ~25 GB/min at 1080p)
 * RENDER_MIN_FREE_GB    free space required on MEDIA_ROOT and on the temp dir before each render and snapshot
 *                       (default 10; decimals allowed; 0 turns the check off)
 * SNAPSHOT_CONCURRENCY  snapshots running at once (default 1); more answer 503 with Retry-After. Each snapshot
 *                       starts one Chrome, so the container runs at most
 *                       RENDER_CONCURRENCY × workers + SNAPSHOT_CONCURRENCY Chrome processes.
 * RENDER_TIMEOUT_S      hard limit of one render (default 14 400 = 4 h)
 * SNAPSHOT_TIMEOUT_S    hard limit of one snapshot request (default 180)
 * GENERATED_TIMEOUT_BASE_S, GENERATED_TIMEOUT_PER_S  deadline of one render, snapshot or `/lint` of a
 *                       `generated_animation` page: BASE + PER × the scene's seconds (defaults 60 and 3; T24c M1),
 *                       never above RENDER_TIMEOUT_S / SNAPSHOT_TIMEOUT_S
 * GENERATED_TEMP_MAX_MB largest browser profile + temporary files one render, snapshot or `/lint` of a
 *                       `generated_animation` page may leave in its work folder (default 256; T24e M-C): above it the
 *                       job fails. Chrome runs with TMPDIR inside the job's work folder for these pages.
 * PROBE_CONCURRENCY     `POST /probe` calls running at once (default 2); more answer 503 with Retry-After. Each
 *                       probe is one ffprobe (two when the container has no frame count), at most 20 s.
 * GSAP_FILE             GSAP build copied into each composition as `_vendor/gsap.min.js`
 * DOTLOTTIE_DIR         dotLottie files checked at image build (`/opt/renderer-vendor/dotlottie`: index.js,
 *                       dotlottie-player.wasm, LICENSE, manifest.json); copied into a `lottie` composition as
 *                       `_vendor/dotlottie/` (decision 107)
 * THREE_DIR             three.js files checked at image build (`/opt/renderer-vendor/three`: three.module.js,
 *                       three.core.js, LICENSE, manifest.json); copied into a `generated_animation` composition as
 *                       `_vendor/three/` (decision 110, T24b)
 * HYPERFRAMES_BIN, FFPROBE_BIN, FFMPEG_BIN  commands (tests point them at fakes)
 * PRODUCER_HEADLESS_SHELL_PATH  pinned chrome-headless-shell (set by the image entrypoint); Remotion uses it too
 * REMOTION_BUNDLE_DIR   Remotion bundle made at image build (default /opt/remotion-bundle; outside /srv/renderer,
 *                       which compose bind-mounts from the checkout)
 * REMOTION_CONCURRENCY  browser tabs of one Remotion render (default 1, like RENDER_WORKERS: one Chrome page per
 *                       render, so both engines are compared with the same CPU budget)
 * REMOTION_BIN          command of the Remotion child (default `node bin/remotion-render.mjs`; tests use a fake)
 * REMOTION_MODULES_DIR  read by the Remotion child: where `node_modules/@remotion/renderer` lives
 *                       (default /opt/renderer-modules)
 */

/** Longest composition (root `data-duration`, seconds) that may render with more than one worker (decision 86). */
export const MULTI_WORKER_MAX_SECONDS = 120;

function positiveInt(env, name, fallback, max = Number.MAX_SAFE_INTEGER) {
  const raw = env[name];
  if (raw === undefined || raw === '') {
    return fallback;
  }
  const value = Number(raw);
  if (!Number.isInteger(value) || value < 1 || value > max) {
    throw new Error(`${name} must be an integer between 1 and ${max}`);
  }
  return value;
}

function nonNegativeNumber(env, name, fallback) {
  const raw = env[name];
  if (raw === undefined || raw === '') {
    return fallback;
  }
  const value = Number(raw);
  if (!Number.isFinite(value) || value < 0) {
    throw new Error(`${name} must be a number of at least 0`);
  }
  return value;
}

/**
 * A command as `[executable, ...leadingArgs]`, e.g. `HYPERFRAMES_BIN="node /x/fake.mjs"` (split on spaces;
 * only for tests and local overrides — the image uses the defaults).
 */
function command(env, name, fallback) {
  const raw = env[name];
  return raw ? raw.trim().split(/\s+/) : [fallback];
}

/**
 * @param {NodeJS.ProcessEnv} env
 */
export function loadConfig(env = process.env) {
  const token = (env.RENDERER_TOKEN ?? '').trim();
  if (token.length < 16) {
    throw new Error('RENDERER_TOKEN must be set (at least 16 characters)');
  }

  return {
    mediaRoot: env.MEDIA_ROOT || '/var/www/html/storage/app/private',
    token,
    port: positiveInt(env, 'RENDERER_PORT', 8080, 65535),
    concurrency: positiveInt(env, 'RENDER_CONCURRENCY', 1, 8),
    workers: positiveInt(env, 'RENDER_WORKERS', 1, 24),
    minFreeGb: nonNegativeNumber(env, 'RENDER_MIN_FREE_GB', 10),
    snapshotConcurrency: positiveInt(env, 'SNAPSHOT_CONCURRENCY', 1, 8),
    probeConcurrency: positiveInt(env, 'PROBE_CONCURRENCY', 2, 16),
    probeTimeoutMs: 20_000,
    tempDir: tmpdir(),
    renderTimeoutMs: positiveInt(env, 'RENDER_TIMEOUT_S', 14_400) * 1000,
    snapshotTimeoutMs: positiveInt(env, 'SNAPSHOT_TIMEOUT_S', 180) * 1000,
    generatedTimeoutBaseMs: positiveInt(env, 'GENERATED_TIMEOUT_BASE_S', 60) * 1000,
    generatedTimeoutPerSecondMs: nonNegativeNumber(env, 'GENERATED_TIMEOUT_PER_S', 3) * 1000,
    generatedTempMaxBytes: positiveInt(env, 'GENERATED_TEMP_MAX_MB', 256, 1_000_000) * 1024 * 1024,
    requestTimeoutMs: 60_000,
    gsapFile: env.GSAP_FILE || '/opt/renderer-vendor/gsap.min.js',
    dotlottieDir: env.DOTLOTTIE_DIR || '/opt/renderer-vendor/dotlottie',
    threeDir: env.THREE_DIR || '/opt/renderer-vendor/three',
    remotionBundleDir: env.REMOTION_BUNDLE_DIR || '/opt/remotion-bundle',
    remotionConcurrency: positiveInt(env, 'REMOTION_CONCURRENCY', 1, 16),
    commands: {
      hyperframes: command(env, 'HYPERFRAMES_BIN', 'hyperframes'),
      ffprobe: command(env, 'FFPROBE_BIN', 'ffprobe'),
      ffmpeg: command(env, 'FFMPEG_BIN', 'ffmpeg'),
      chromium: env.PRODUCER_HEADLESS_SHELL_PATH ? [env.PRODUCER_HEADLESS_SHELL_PATH] : null,
      remotion: env.REMOTION_BIN ? env.REMOTION_BIN.trim().split(/\s+/) : [process.execPath, REMOTION_CHILD],
    },
  };
}
