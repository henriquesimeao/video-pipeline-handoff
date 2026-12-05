import { rename, rm, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { renderArgs, snapshotArgs, snapshotFileName } from './args.mjs';
import { installVendor, stageWithVariables } from './composition.mjs';
import { HttpError } from './errors.mjs';
import { isInside } from './paths.mjs';
import { runProcess } from './process.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const VERSION_TIMEOUT_MS = 15_000;
export const STAGING_DIR = '.staging';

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

function describeFailure(label, result) {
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

export class HyperFrames {
  /**
   * @param {{paths: import('./paths.mjs').MediaPaths, rendersDir: string, config: ReturnType<typeof import('./config.mjs').loadConfig>}} options
   */
  constructor({ paths, rendersDir, config }) {
    this.paths = paths;
    this.rendersDir = rendersDir;
    this.config = config;
    this.versionsCache = null;
  }

  /**
   * Composition folder and file, both existing and inside MEDIA_ROOT; the file also inside the folder.
   */
  async composition(compositionDir, composition) {
    const dir = await this.paths.existing(compositionDir, 'composition_dir', 'directory');
    const file = await this.paths.existing(`${compositionDir}/${composition}`, 'composition', 'file');
    if (!isInside(dir, file)) {
      throw new HttpError(422, 'path_escape', 'composition must be inside composition_dir');
    }

    return dir;
  }

  /**
   * Checks before queueing: the composition exists inside MEDIA_ROOT and the output path is writable there
   * (missing parent folders are created). The job checks again when it starts.
   */
  async validateRender(request) {
    await this.composition(request.compositionDir, request.composition);
    await this.paths.writable(request.output, 'output');
  }

  /**
   * Runs one render job (called by the queue). The MP4 is written to a hidden partial file next to the
   * output and renamed when HyperFrames succeeds, so `output` never holds a half-written video.
   *
   * @param {ReturnType<typeof import('./args.mjs').parseRenderRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async render(request, hooks) {
    const compositionDir = await this.composition(request.compositionDir, request.composition);
    const output = await this.paths.writable(request.output, 'output');
    await installVendor(compositionDir, this.config.gsapFile);

    let variablesFile = null;
    if (request.variables) {
      variablesFile = path.join(this.rendersDir, request.id, 'variables.json');
      await writeFile(variablesFile, JSON.stringify(request.variables));
    }

    const partial = path.join(path.dirname(output), `.${path.basename(output, '.mp4')}.${request.id}.partial.mp4`);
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

    const size = result.code === 0 ? await stat(partial).then((info) => info.size, () => 0) : 0;
    if (result.code !== 0 || size === 0) {
      await rm(partial, { force: true });
      throw new ProcessFailed(result.code === 0 ? 'hyperframes render: no output written' : describeFailure('hyperframes render', result), result.tail);
    }
    await rename(partial, output);

    return {
      output: this.paths.relative(output),
      size_bytes: size,
      duration_ms: await this.durationMs(output),
      log_tail: result.tail,
    };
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
   *
   * @param {ReturnType<typeof import('./args.mjs').parseSnapshotRequest>} request
   * @param {AbortSignal} signal aborted when the client goes away
   */
  async snapshot(request, signal) {
    const compositionDir = await this.composition(request.compositionDir, 'index.html');
    const outputDir = await this.paths.writable(request.outputDir, 'output_dir', { directory: true });
    await installVendor(compositionDir, this.config.gsapFile);

    const staged = request.variables && Object.keys(request.variables).length > 0
      ? await stageWithVariables(compositionDir, path.join(this.rendersDir, STAGING_DIR), request.variables)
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

    const names = request.at.map((time) => snapshotFileName(time));
    for (const name of names) {
      const info = await stat(path.join(outputDir, name)).catch(() => null);
      if (!info?.isFile() || info.size === 0) {
        throw Object.assign(new HttpError(500, 'snapshot_failed', `hyperframes snapshot: ${name} was not written`), { tail: result.tail });
      }
    }

    return names.map((name) => this.paths.relative(path.join(outputDir, name)));
  }

  /**
   * Versions for `/health`, cached once all three are known.
   */
  async versions() {
    if (this.versionsCache) {
      return this.versionsCache;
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
    if (hyperframes && ffmpeg && chromium) {
      this.versionsCache = versions;
    }

    return versions;
  }
}
