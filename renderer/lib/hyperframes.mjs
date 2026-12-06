import { lstat, mkdir, readFile, rename, rm, stat, statfs, unlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { renderArgs, snapshotArgs, snapshotFileName } from './args.mjs';
import { compositionDurationSeconds, installVendor, stageWithVariables } from './composition.mjs';
import { MULTI_WORKER_MAX_SECONDS } from './config.mjs';
import { HttpError, invalid } from './errors.mjs';
import { SERVICE_DIR, STAGING_DIR, assertNoSymlinks, assertNotSymlink, isInside } from './paths.mjs';
import { runProcess } from './process.mjs';
import { WORK_DIR } from './queue.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const VERSION_TIMEOUT_MS = 15_000;
/** How long a `/health` answer with a missing tool is reused before the tools are asked again. */
export const MISSING_TOOL_CACHE_MS = 60_000;
const GB = 1024 ** 3;

/**
 * Error of a child process, carrying its output tail for the job status.
 */
export class ProcessFailed extends Error {
  constructor(message, tail) {
    super(message);
    this.name = 'ProcessFailed';
    this.tail = tail;
  }
}

export function describeFailure(label, result) {
  if (result.error) {
    return `${label}: could not start (${result.error.code ?? result.error.message})`;
  }
  if (result.timedOut) {
    return `${label}: timed out`;
  }
  if (result.aborted) {
    return `${label}: cancelled`;
  }
  const last = result.tail.at(-1);

  return `${label}: exit ${result.code ?? result.signal}${last ? ` — ${last}` : ''}`;
}

/**
 * Progress (0–1) from a line of `hyperframes render` output. The CLI prints machine-readable lines such as
 * `@hf-progress {"code":"capture","done":8,"total":90,"pct":29}` next to its progress bar; those win.
 * Otherwise the last percentage on the line (`… 42%`) is used. Null when the line has none.
 */
export function progressFromLine(line) {
  const marker = line.indexOf('@hf-progress ');
  if (marker !== -1) {
    try {
      const pct = JSON.parse(line.slice(marker + '@hf-progress '.length)).pct;
      return typeof pct === 'number' && pct >= 0 && pct <= 100 ? pct / 100 : null;
    } catch {
      return null;
    }
  }
  const matches = [...line.matchAll(/(\d{1,3}(?:\.\d+)?)\s?%/g)];
  if (matches.length === 0) {
    return null;
  }
  const value = Number(matches.at(-1)[1]);

  return value >= 0 && value <= 100 ? value / 100 : null;
}

/**
 * Free bytes for an unprivileged user on the filesystem holding `dir`.
 */
export async function freeBytes(dir) {
  const info = await statfs(dir);

  return Number(info.bavail) * Number(info.bsize);
}

/**
 * Counting semaphore without a wait list: {@link Slots.tryAcquire} answers at once.
 */
export class Slots {
  constructor(capacity) {
    this.capacity = capacity;
    this.used = 0;
  }

  /** @returns {(() => void)|null} a release function (idempotent), or null when every slot is taken */
  tryAcquire() {
    if (this.used >= this.capacity) {
      return null;
    }
    this.used += 1;
    let released = false;

    return () => {
      if (!released) {
        released = true;
        this.used -= 1;
      }
    };
  }
}

export class HyperFrames {
  /**
   * @param {{paths: import('./paths.mjs').MediaPaths, config: ReturnType<typeof import('./config.mjs').loadConfig>, freeBytes?: (dir: string) => Promise<number>, now?: () => number}} options
   */
  constructor({ paths, config, freeBytes: measure = freeBytes, now = Date.now }) {
    this.paths = paths;
    this.config = config;
    this.serviceDir = paths.reservedPath(SERVICE_DIR);
    this.stagingDir = paths.reservedPath(STAGING_DIR);
    this.measureFree = measure;
    this.now = now;
    this.versionsCache = null;
  }

  /**
   * Composition folder and file, both existing and inside MEDIA_ROOT; the file also inside the folder, and no
   * symlink anywhere in the folder.
   *
   * @returns {Promise<{dir: string, file: string}>}
   */
  async composition(compositionDir, composition) {
    const dir = await this.paths.existing(compositionDir, 'composition_dir', 'directory');
    const file = await this.paths.existing(`${compositionDir}/${composition}`, 'composition', 'file');
    if (!isInside(dir, file)) {
      throw new HttpError(422, 'path_escape', 'composition must be inside composition_dir');
    }
    await assertNoSymlinks(dir, 'composition_dir');

    return { dir, file };
  }

  /**
   * Decision 86: more than one worker only for a composition whose root `data-duration` is known and at most
   * {@link MULTI_WORKER_MAX_SECONDS} s (with 2+ workers HyperFrames writes every frame to disk).
   */
  async assertWorkers(request, compositionFile) {
    if (request.workers <= 1) {
      return;
    }
    const seconds = compositionDurationSeconds(await readFile(compositionFile, 'utf8'));
    if (seconds === null || seconds > MULTI_WORKER_MAX_SECONDS) {
      throw invalid(
        'workers_not_allowed',
        `workers > 1 needs a composition root data-duration of at most ${MULTI_WORKER_MAX_SECONDS} s `
          + `(found ${seconds === null ? 'none' : `${seconds} s`}); use workers 1`,
      );
    }
  }

  /**
   * Refuses to start when MEDIA_ROOT or the temp dir has less than RENDER_MIN_FREE_GB free (HTTP 507).
   */
  async assertFreeSpace() {
    const required = this.config.minFreeGb * GB;
    if (!(required > 0)) {
      return;
    }
    for (const [label, dir] of [['MEDIA_ROOT', this.paths.root], ['the temp dir', this.config.tempDir]]) {
      const free = await this.measureFree(dir);
      if (free < required) {
        throw new HttpError(
          507,
          'insufficient_storage',
          `not enough free disk space on ${label}: ${(free / GB).toFixed(1)} GB free, at least ${this.config.minFreeGb} GB required (RENDER_MIN_FREE_GB)`,
        );
      }
    }
  }

  /**
   * Checks before queueing: the composition exists inside MEDIA_ROOT without symlinks, the worker count is
   * allowed for it, and the output path is writable there (missing parent folders are created). The job checks
   * again when it starts.
   */
  async validateRender(request) {
    const { file } = await this.composition(request.compositionDir, request.composition);
    await this.assertWorkers(request, file);
    await this.paths.writable(request.output, 'output');
  }

  /**
   * Runs one render job (called by the queue). HyperFrames writes into the job's own work folder
   * (`renders/.service/<id>/work/`); the MP4 is moved over `output` only when it succeeded, so `output` never
   * holds a half-written video, and an existing symlink at `output` is refused instead of written through.
   *
   * @param {ReturnType<typeof import('./args.mjs').parseRenderRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async render(request, hooks) {
    const { dir: compositionDir, file } = await this.composition(request.compositionDir, request.composition);
    await this.assertWorkers(request, file);
    const output = await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();
    await installVendor(compositionDir, this.config.gsapFile);

    const jobDir = path.join(this.serviceDir, request.id);
    const workDir = path.join(jobDir, WORK_DIR);
    await rm(workDir, { recursive: true, force: true });
    await mkdir(workDir, { recursive: true });

    let variablesFile = null;
    if (request.variables) {
      variablesFile = path.join(jobDir, 'variables.json');
      await writeFile(variablesFile, JSON.stringify(request.variables));
    }

    const partial = path.join(workDir, 'output.mp4');
    try {
      const lines = [];
      const result = await runProcess(this.config.commands.hyperframes, renderArgs(request, { compositionDir, output: partial, variablesFile }), {
        timeoutMs: this.config.renderTimeoutMs,
        signal: hooks.signal,
        // RENDER_CONCURRENCY is the only limit; the CLI's own per-account lock would serialise our jobs.
        env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' },
        onLine: (line) => {
          lines.push(line);
          if (lines.length > 50) {
            lines.shift();
          }
          hooks.log([...lines]);
          const value = progressFromLine(line);
          if (value !== null) {
            hooks.progress(value);
          }
        },
      });
      hooks.log(result.tail);

      const size = result.code === 0 ? await stat(partial).then((info) => (info.isFile() ? info.size : 0), () => 0) : 0;
      if (result.code !== 0 || size === 0) {
        throw new ProcessFailed(result.code === 0 ? 'hyperframes render: no output written' : describeFailure('hyperframes render', result), result.tail);
      }

      // The output folder may have changed while rendering: check it again right before the move.
      const target = await this.paths.writable(request.output, 'output');
      await assertNotSymlink(target, 'output');
      await rename(partial, target);

      return {
        output: this.paths.relative(target),
        size_bytes: size,
        duration_ms: await this.durationMs(target),
        log_tail: result.tail,
      };
    } finally {
      await rm(workDir, { recursive: true, force: true });
    }
  }

  /**
   * Container duration in ms from ffprobe, or null when it cannot be read.
   */
  async durationMs(file) {
    const result = await runProcess(this.config.commands.ffprobe, [
      '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', file,
    ], { timeoutMs: PROBE_TIMEOUT_MS });
    const seconds = Number.parseFloat(result.stdout.trim());

    return result.code === 0 && Number.isFinite(seconds) ? Math.round(seconds * 1000) : null;
  }

  /**
   * Captures PNG stills synchronously. Returns their paths relative to MEDIA_ROOT, in the order of `at`.
   * A symlink already sitting at a still's name is removed first (HyperFrames would write through it), and
   * every still must be a regular file afterwards.
   *
   * @param {ReturnType<typeof import('./args.mjs').parseSnapshotRequest>} request
   * @param {AbortSignal} signal aborted when the client goes away
   */
  async snapshot(request, signal) {
    const { dir: compositionDir } = await this.composition(request.compositionDir, 'index.html');
    const outputDir = await this.paths.writable(request.outputDir, 'output_dir', { directory: true });
    await this.assertFreeSpace();
    await installVendor(compositionDir, this.config.gsapFile);

    const names = request.at.map((time) => snapshotFileName(time));
    for (const name of names) {
      const target = path.join(outputDir, name);
      const info = await lstat(target).catch((error) => (error.code === 'ENOENT' ? null : Promise.reject(error)));
      if (info?.isSymbolicLink()) {
        // Removes the link itself (never its target); outputDir is already checked to be inside MEDIA_ROOT.
        await unlink(target);
      } else if (info && !info.isFile()) {
        throw invalid('invalid_path', `output_dir/${name} exists and is not a file`);
      }
    }

    const staged = request.variables && Object.keys(request.variables).length > 0
      ? await stageWithVariables(compositionDir, this.stagingDir, request.variables)
      : null;

    let result;
    try {
      result = await runProcess(this.config.commands.hyperframes, snapshotArgs(request, { compositionDir: staged?.dir ?? compositionDir, outputDir }), {
        timeoutMs: this.config.snapshotTimeoutMs,
        signal,
      });
    } finally {
      await staged?.cleanup();
    }

    if (result.code !== 0) {
      throw Object.assign(new HttpError(500, 'snapshot_failed', describeFailure('hyperframes snapshot', result)), { tail: result.tail });
    }

    for (const name of names) {
      const info = await lstat(path.join(outputDir, name)).catch(() => null);
      if (!info?.isFile() || info.size === 0) {
        throw Object.assign(new HttpError(500, 'snapshot_failed', `hyperframes snapshot: ${name} was not written`), { tail: result.tail });
      }
    }

    return names.map((name) => this.paths.relative(path.join(outputDir, name)));
  }

  /**
   * Versions for `/health`. Cached for good once all three are known; a result with a missing tool is reused
   * for {@link MISSING_TOOL_CACHE_MS}, so a broken image is not probed on every healthcheck.
   */
  async versions() {
    if (this.versionsCache && (this.versionsCache.complete || this.now() < this.versionsCache.expiresAt)) {
      return this.versionsCache.versions;
    }
    const first = async (command, args, pattern) => {
      if (!command) {
        return null;
      }
      const result = await runProcess(command, args, { timeoutMs: VERSION_TIMEOUT_MS });
      const line = result.code === 0 ? result.stdout.split('\n').find((text) => text.trim() !== '') : undefined;
      if (!line) {
        return null;
      }
      const match = pattern ? pattern.exec(line) : null;

      return (match ? match[1] : line).trim();
    };
    const [hyperframes, ffmpeg, chromium] = await Promise.all([
      first(this.config.commands.hyperframes, ['--version'], null),
      first(this.config.commands.ffmpeg, ['-version'], /version\s+(\S+)/),
      first(this.config.commands.chromium, ['--version'], null),
    ]);
    const versions = { hyperframes, ffmpeg, chromium };
    const complete = Boolean(hyperframes && ffmpeg && chromium);
    this.versionsCache = { versions, complete, expiresAt: this.now() + MISSING_TOOL_CACHE_MS };

    return versions;
  }
}
