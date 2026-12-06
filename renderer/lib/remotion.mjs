import { mkdir, rename, rm, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { remotionArgs, remotionJob } from './args.mjs';
import { parseVideoProbe, probeVideoArgs } from './assembly.mjs';
import { REMOTION_CHILD } from './config.mjs';
import { HttpError } from './errors.mjs';
import { MISSING_TOOL_CACHE_MS, ProcessFailed, describeFailure } from './hyperframes.mjs';
import { SERVICE_DIR, assertNoSymlinks, assertNotSymlink } from './paths.mjs';
import { runProcess } from './process.mjs';
import { WORK_DIR } from './queue.mjs';
import { bundleContentHash } from '../remotion/bundle-hash.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const VERSION_TIMEOUT_MS = 15_000;
/** Marker of the progress lines printed by `bin/remotion-render.mjs`. */
export const PROGRESS_MARKER = '@remotion-progress ';

/**
 * Progress (0–1) from a line of the Remotion child (`@remotion-progress {"progress":0.42,…}`), or null.
 * `progress` is Remotion's own `onProgress` value (rendering and encoding together).
 */
export function remotionProgressFromLine(line) {
  const marker = line.indexOf(PROGRESS_MARKER);
  if (marker === -1) {
    return null;
  }
  try {
    const value = JSON.parse(line.slice(marker + PROGRESS_MARKER.length)).progress;
    return typeof value === 'number' && value >= 0 && value <= 1 ? value : null;
  } catch {
    return null;
  }
}

/**
 * Remotion engine of `POST /renders` (decision 102). Same queue, ids, statuses, timeouts, cancellation and
 * restart handling as HyperFrames renders; only the work differs:
 *
 * - the composition folder (inside MEDIA_ROOT, no symlinks) holds only the scene's `media/…`; the templates are
 *   React compositions of the bundle built into the image (REMOTION_BUNDLE_DIR), never bundled at runtime;
 * - the render runs in a child process (`bin/remotion-render.mjs`, argument array, own process group, no
 *   RENDERER_TOKEN) that serves the folder's `media/` on 127.0.0.1 for the page and calls `renderMedia()`
 *   with the image's chrome-headless-shell; variables travel in a job file, never on the command line;
 * - the MP4 (H.264 yuv420p, no audio, exactly `frames` frames, checked with ffprobe) is written in the job's
 *   work folder and renamed over `output` only when it succeeded.
 */
export class Remotion {
  /**
   * @param {{paths: import('./paths.mjs').MediaPaths, config: ReturnType<typeof import('./config.mjs').loadConfig>, assertFreeSpace: () => Promise<void>, now?: () => number}} options
   */
  constructor({ paths, config, assertFreeSpace, now = Date.now }) {
    this.paths = paths;
    this.config = config;
    this.assertFreeSpace = assertFreeSpace;
    this.serviceDir = paths.reservedPath(SERVICE_DIR);
    this.now = now;
    this.healthCache = null;
    /** The child command; a config without one (older test configs) gets the default `node bin/remotion-render.mjs`. */
    this.command = config.commands.remotion ?? [process.execPath, REMOTION_CHILD];
  }

  async compositionDir(request) {
    const dir = await this.paths.existing(request.compositionDir, 'composition_dir', 'directory');
    await assertNoSymlinks(dir, 'composition_dir');

    return dir;
  }

  /**
   * Checks before queueing (the job checks again when it starts): the folder exists inside MEDIA_ROOT without
   * symlinks and the output is writable there.
   */
  async validate(request) {
    await this.compositionDir(request);
    await this.paths.writable(request.output, 'output');
    await this.assertAvailable();
  }

  /** 503 `engine_unavailable` when the image has no Remotion bundle or renderer (`/health` says why). */
  async assertAvailable() {
    if (!(await this.health()).ok) {
      throw new HttpError(503, 'engine_unavailable', 'Remotion is not available in this image (no bundle or no @remotion/renderer; see /health)');
    }
  }

  /**
   * @param {ReturnType<typeof import('./args.mjs').parseRemotionRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async render(request, hooks) {
    const compositionDir = await this.compositionDir(request);
    await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();
    await this.assertAvailable();

    const jobDir = path.join(this.serviceDir, request.id);
    const workDir = path.join(jobDir, WORK_DIR);
    await rm(workDir, { recursive: true, force: true });
    await mkdir(workDir, { recursive: true });
    const partial = path.join(workDir, 'output.mp4');
    const jobFile = path.join(jobDir, 'remotion-job.json');
    await writeFile(jobFile, JSON.stringify(remotionJob(request, {
      bundleDir: this.config.remotionBundleDir,
      compositionDir,
      output: partial,
      browserExecutable: this.config.commands.chromium?.[0] ?? null,
      concurrency: this.config.remotionConcurrency ?? 1,
      timeoutMs: this.config.renderTimeoutMs,
    })));

    try {
      const lines = [];
      const result = await runProcess(this.command, remotionArgs(jobFile), {
        timeoutMs: this.config.renderTimeoutMs,
        signal: hooks.signal,
        onLine: (line) => {
          const value = remotionProgressFromLine(line);
          if (value !== null) {
            hooks.progress(value);
            return;
          }
          lines.push(line);
          if (lines.length > 50) {
            lines.shift();
          }
          hooks.log([...lines]);
        },
      });
      const tail = result.tail.filter((line) => !line.includes(PROGRESS_MARKER));
      hooks.log(tail);

      const size = result.code === 0 ? await stat(partial).then((info) => (info.isFile() ? info.size : 0), () => 0) : 0;
      if (result.code !== 0 || size === 0) {
        throw new ProcessFailed(result.code === 0 ? 'remotion render: no output written' : describeFailure('remotion render', result), tail);
      }

      const probe = await this.probe(partial);
      if (!probe || probe.codec !== 'h264') {
        throw new ProcessFailed(`remotion render: the output is not an H.264 video (${probe?.codec ?? 'unreadable'})`, tail);
      }
      if (probe.frames !== request.frames) {
        throw Object.assign(
          new ProcessFailed(`remotion render: ${probe.frames ?? 'an unknown number of'} frames written; ${request.frames} requested`, tail),
          { code: 'frame_mismatch' },
        );
      }

      const target = await this.paths.writable(request.output, 'output');
      await assertNotSymlink(target, 'output');
      await rename(partial, target);

      return {
        output: this.paths.relative(target),
        size_bytes: size,
        duration_ms: probe.durationS === null ? null : Math.round(probe.durationS * 1000),
        log_tail: tail,
      };
    } finally {
      await rm(workDir, { recursive: true, force: true });
      await rm(jobFile, { force: true });
    }
  }

  async probe(file) {
    const result = await runProcess(this.config.commands.ffprobe, probeVideoArgs(file), { timeoutMs: PROBE_TIMEOUT_MS });

    return result.code === 0 ? parseVideoProbe(result.stdout) : null;
  }

  /**
   * `/health` part of the engine: `remotion` (version of `@remotion/renderer`, from the child's `--version`) and
   * `remotion_bundle` (SHA-256 of the bundle content, `bundleContentHash()`, computed from the files of
   * REMOTION_BUNDLE_DIR). `ok` needs both and the bundle's `index.html`. Cached for good once complete (the bundle
   * is part of the image and never changes while the service runs); a missing part is reused for
   * {@link MISSING_TOOL_CACHE_MS} like the other tools.
   *
   * @returns {Promise<{ok: boolean, remotion: string|null, remotion_bundle: string|null}>}
   */
  async health() {
    if (this.healthCache && (this.healthCache.value.ok || this.now() < this.healthCache.expiresAt)) {
      return this.healthCache.value;
    }
    const [version, bundle] = await Promise.all([this.version(), this.bundleHash()]);
    const value = { ok: Boolean(version && bundle), remotion: version, remotion_bundle: bundle };
    this.healthCache = { value, expiresAt: this.now() + MISSING_TOOL_CACHE_MS };

    return value;
  }

  async version() {
    const result = await runProcess(this.command, ['--version'], { timeoutMs: VERSION_TIMEOUT_MS });
    const line = result.code === 0 ? result.stdout.split('\n').find((text) => text.trim() !== '') : undefined;

    return line ? line.trim() : null;
  }

  async bundleHash() {
    const dir = this.config.remotionBundleDir;
    try {
      const index = await stat(path.join(dir, 'index.html'));
      return index.isFile() ? await bundleContentHash(dir) : null;
    } catch {
      return null;
    }
  }
}
