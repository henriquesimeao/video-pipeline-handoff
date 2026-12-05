/**
 * Service configuration from the environment (compose.yaml sets these).
 *
 * MEDIA_ROOT          every path of a request is relative to it (default /var/www/html/storage/app/private)
 * RENDERER_TOKEN      shared secret for X-Renderer-Token (required, never logged)
 * RENDERER_PORT       HTTP port inside the container (default 8080; no host port)
 * RENDER_CONCURRENCY  renders running at once (default 1)
 * RENDER_WORKERS      default `--workers` of a render (default 2)
 * RENDER_TIMEOUT_S    hard limit of one render (default 14 400 = 4 h)
 * SNAPSHOT_TIMEOUT_S  hard limit of one snapshot request (default 180)
 * GSAP_FILE           GSAP build copied into each composition as `_vendor/gsap.min.js`
 * HYPERFRAMES_BIN, FFPROBE_BIN, FFMPEG_BIN  commands (tests point them at fakes)
 * PRODUCER_HEADLESS_SHELL_PATH  pinned chrome-headless-shell (set by the image entrypoint)
 */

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
    workers: positiveInt(env, 'RENDER_WORKERS', 2, 24),
    renderTimeoutMs: positiveInt(env, 'RENDER_TIMEOUT_S', 14_400) * 1000,
    snapshotTimeoutMs: positiveInt(env, 'SNAPSHOT_TIMEOUT_S', 180) * 1000,
    gsapFile: env.GSAP_FILE || '/opt/renderer-vendor/gsap.min.js',
    commands: {
      hyperframes: command(env, 'HYPERFRAMES_BIN', 'hyperframes'),
      ffprobe: command(env, 'FFPROBE_BIN', 'ffprobe'),
      ffmpeg: command(env, 'FFMPEG_BIN', 'ffmpeg'),
      chromium: env.PRODUCER_HEADLESS_SHELL_PATH ? [env.PRODUCER_HEADLESS_SHELL_PATH] : null,
    },
  };
}
