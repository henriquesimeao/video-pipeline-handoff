import { mkdir, readFile, rename, rm, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { remotionArgs, remotionJob } from './args.mjs';
import { FILE_ONLY, parseVideoProbe } from './assembly.mjs';
import { CLIP_TEMPLATE, ClipFitter } from './clip.mjs';
import { REMOTION_CHILD } from './config.mjs';
import { HttpError } from './errors.mjs';
import { MISSING_TOOL_CACHE_MS, ProcessFailed, describeFailure } from './hyperframes.mjs';
import { SERVICE_DIR, assertNoSymlinks, assertNotSymlink } from './paths.mjs';
import { MediaProber } from './probe.mjs';
import { killJobProcesses } from './procfs.mjs';
import { runProcess } from './process.mjs';
import { WORK_DIR } from './queue.mjs';
import { BUNDLE_MANIFEST, RENDERER_ROOT, bundleContentHash, sourceHash } from '../remotion/bundle-hash.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const VERSION_TIMEOUT_MS = 15_000;
/** Marker of the progress lines printed by `bin/remotion-render.mjs`. */
export const PROGRESS_MARKER = '@remotion-progress ';
/** Marker of the line with the browser pid printed by `bin/remotion-render.mjs` (same value as there). */
export const BROWSER_MARKER = '@remotion-browser ';
/** Name of the job file the child reads, inside the job's work folder (removed with it; T16d L3). */
export const JOB_FILE = 'remotion-job.json';
/** Size of every Remotion composition (decision 67). */
export const REMOTION_WIDTH = 1920;
export const REMOTION_HEIGHT = 1080;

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

/** Browser pid from a `@remotion-browser {"pid":…}` line of the child, or null. */
export function browserPidFromLine(line) {
  if (!line.startsWith(BROWSER_MARKER)) {
    return null;
  }
  try {
    const pid = JSON.parse(line.slice(BROWSER_MARKER.length)).pid;
    return Number.isInteger(pid) && pid > 1 ? pid : null;
  } catch {
    return null;
  }
}

/**
 * ffprobe of a Remotion output: every stream (to see an audio track) plus the container.
 */
export function probeOutputArgs(file) {
  return [
    ...FILE_ONLY, '-v', 'error',
    '-show_entries', 'stream=codec_type,codec_name,profile,width,height,r_frame_rate,pix_fmt,nb_frames:format=format_name,duration',
    '-of', 'json', file,
  ];
}

/**
 * Parsed {@link probeOutputArgs} answer: the first video stream (as {@link parseVideoProbe}) and the number of audio
 * streams; null when it has no readable video stream.
 */
export function parseOutputProbe(stdout) {
  let data;
  try {
    data = JSON.parse(stdout);
  } catch {
    return null;
  }
  const streams = Array.isArray(data?.streams) ? data.streams : [];
  const video = streams.find((stream) => stream.codec_type === 'video');
  const parsed = video ? parseVideoProbe(JSON.stringify({ streams: [video], format: data.format ?? {} })) : null;

  return parsed && { ...parsed, audioStreams: streams.filter((stream) => stream.codec_type === 'audio').length };
}

/**
 * What is wrong with a Remotion output for its request (T16d L1), or null when it is what the contract promises:
 * H.264, 1920×1080, exactly `fps`, `yuv420p`, no audio stream, exactly `frames` frames.
 *
 * @returns {{code: string, message: string}|null}
 */
export function outputProblem(probe, request) {
  const fail = (message, code = 'invalid_output') => ({ code, message: `remotion render: ${message}` });
  if (!probe) {
    return fail('the output has no readable video stream');
  }
  if (probe.codec !== 'h264') {
    return fail(`the output is not an H.264 video (${probe.codec ?? 'unknown codec'})`);
  }
  if (probe.width !== REMOTION_WIDTH || probe.height !== REMOTION_HEIGHT) {
    return fail(`the output is ${probe.width}x${probe.height}; ${REMOTION_WIDTH}x${REMOTION_HEIGHT} expected`);
  }
  if (probe.fps !== request.fps) {
    return fail(`the output runs at ${probe.rate || 'an unknown rate'} fps; ${request.fps} expected`);
  }
  if (probe.pixFmt !== 'yuv420p') {
    return fail(`the output pixel format is ${probe.pixFmt ?? 'unknown'}; yuv420p expected`);
  }
  if (probe.audioStreams > 0) {
    return fail(`the output has ${probe.audioStreams} audio stream(s); none expected`);
  }
  if (probe.frames !== request.frames) {
    return fail(`${probe.frames ?? 'an unknown number of'} frames written; ${request.frames} requested`, 'frame_mismatch');
  }

  return null;
}

/**
 * Remotion engine of `POST /renders` (decision 102). Same queue, ids, statuses, timeouts, cancellation and
 * restart handling as HyperFrames renders; only the work differs:
 *
 * - the composition folder (inside MEDIA_ROOT, no symlinks) holds only the scene's `media/…`; the templates are
 *   React compositions of the bundle built into the image (REMOTION_BUNDLE_DIR), never bundled at runtime;
 * - the render runs in a child process (`bin/remotion-render.mjs`, argument array, own process group, no
 *   RENDERER_TOKEN) that serves the folder's `media/` on 127.0.0.1 for the page and calls `renderMedia()`
 *   with the image's chrome-headless-shell; variables travel in a job file in the job's work folder, never on
 *   the command line;
 * - the child runs with TMPDIR (and TMP, TEMP) = the job's work folder, so Chrome's profile and Remotion's
 *   temporary files are removed with that folder (also by `recover()` after a crash). Remotion starts Chrome
 *   `detached` (its own process group), so the group kill of `runProcess` does not reach it: after the child ends,
 *   however it ended, the browser group the child reported (`@remotion-browser`) is killed, then any process whose
 *   command line still names the work folder (T16d M1/M4);
 * - the MP4 (H.264 yuv420p 1920×1080, `fps`, no audio, exactly `frames` frames, checked with ffprobe) is written in
 *   the work folder and renamed over `output` only when it passed the checks;
 * - a `character_clip` scene (T18b) renders from a copy of its folder in the work folder, with the clip fitted to
 *   the scene by FFmpeg (lib/clip.mjs); fitting and rendering share RENDER_TIMEOUT_S.
 */
export class Remotion {
  /**
   * @param {{paths: import('./paths.mjs').MediaPaths, config: ReturnType<typeof import('./config.mjs').loadConfig>, assertFreeSpace: () => Promise<void>, now?: () => number, sourcesRoot?: string, logger?: {warn: (...args: unknown[]) => void}}} options
   */
  constructor({ paths, config, assertFreeSpace, now = Date.now, sourcesRoot = RENDERER_ROOT, logger = console, clips = null }) {
    this.paths = paths;
    this.config = config;
    this.assertFreeSpace = assertFreeSpace;
    this.serviceDir = paths.reservedPath(SERVICE_DIR);
    this.now = now;
    this.sourcesRoot = sourcesRoot;
    this.logger = logger;
    this.healthCache = null;
    /** The child command; a config without one (older test configs) gets the default `node bin/remotion-render.mjs`. */
    this.command = config.commands.remotion ?? [process.execPath, REMOTION_CHILD];
    this.clips = clips ?? new ClipFitter({
      ffmpeg: config.commands.ffmpeg,
      prober: new MediaProber({ ffprobe: config.commands.ffprobe, timeoutMs: config.probeTimeoutMs }),
    });
  }

  async compositionDir(request) {
    const dir = await this.paths.existing(request.compositionDir, 'composition_dir', 'directory');
    await assertNoSymlinks(dir, 'composition_dir');

    return dir;
  }

  /**
   * Checks before queueing (the job checks again when it starts): the folder exists inside MEDIA_ROOT without
   * symlinks, the output is writable there, and a `character_clip` scene has its clip (lib/clip.mjs `check()`).
   */
  async validate(request) {
    const dir = await this.compositionDir(request);
    await this.paths.writable(request.output, 'output');
    await this.assertAvailable();
    if (request.template === CLIP_TEMPLATE) {
      await this.clips.check({ compositionDir: dir, variables: request.variables, limited: true });
    }
  }

  /** 503 `engine_unavailable` when the engine is not usable (`/health` says why in `remotion_problem`). */
  async assertAvailable() {
    const health = await this.health();
    if (!health.ok) {
      throw new HttpError(503, 'engine_unavailable', `Remotion is not available: ${health.problem}`);
    }
  }

  /**
   * @param {ReturnType<typeof import('./args.mjs').parseRemotionRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async render(request, hooks) {
    const deadline = Date.now() + this.config.renderTimeoutMs;
    const compositionDir = await this.compositionDir(request);
    await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();
    await this.assertAvailable();

    const jobDir = path.join(this.serviceDir, request.id);
    const workDir = path.join(jobDir, WORK_DIR);
    await rm(workDir, { recursive: true, force: true });
    await mkdir(workDir, { recursive: true });
    const partial = path.join(workDir, 'output.mp4');
    const jobFile = path.join(workDir, JOB_FILE);

    const browserPids = new Set();
    try {
      // A character_clip scene renders from a copy of its folder with the fitted clip (lib/clip.mjs), in the work folder.
      const sceneDir = request.template === CLIP_TEMPLATE
        ? (await this.clips.stage({
          compositionDir,
          targetDir: path.join(workDir, 'composition'),
          variables: request.variables,
          sceneFrames: request.frames,
          fps: request.fps,
          timeoutMs: deadline - Date.now(),
          signal: hooks.signal,
          log: hooks.log,
          assertSpace: this.assertFreeSpace,
        })).dir
        : compositionDir;
      const timeoutMs = Math.max(1, deadline - Date.now());
      await writeFile(jobFile, JSON.stringify(remotionJob(request, {
        bundleDir: this.config.remotionBundleDir,
        compositionDir: sceneDir,
        output: partial,
        browserExecutable: this.config.commands.chromium?.[0] ?? null,
        concurrency: this.config.remotionConcurrency ?? 1,
        timeoutMs,
      })));

      const lines = [];
      const result = await runProcess(this.command, remotionArgs(jobFile), {
        timeoutMs,
        signal: hooks.signal,
        env: { ...process.env, TMPDIR: workDir, TMP: workDir, TEMP: workDir },
        onLine: (line) => {
          const pid = browserPidFromLine(line);
          if (pid !== null) {
            browserPids.add(pid);
            return;
          }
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
      const tail = result.tail.filter((line) => !line.includes(PROGRESS_MARKER) && !line.startsWith(BROWSER_MARKER));
      hooks.log(tail);

      const size = result.code === 0 ? await stat(partial).then((info) => (info.isFile() ? info.size : 0), () => 0) : 0;
      if (result.code !== 0 || size === 0) {
        throw new ProcessFailed(result.code === 0 ? 'remotion render: no output written' : describeFailure('remotion render', result), tail);
      }

      const probe = await this.probe(partial);
      const problem = outputProblem(probe, request);
      if (problem) {
        throw Object.assign(new ProcessFailed(problem.message, tail), { code: problem.code });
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
      const killed = await killJobProcesses(workDir, { reportedPids: browserPids });
      if (killed.length > 0) {
        this.logger.warn(`[renderer] ${request.id}: killed ${killed.length} leftover Remotion process(es): ${killed.join(', ')}`);
      }
      await rm(workDir, { recursive: true, force: true });
    }
  }

  async probe(file) {
    const result = await runProcess(this.config.commands.ffprobe, probeOutputArgs(file), { timeoutMs: PROBE_TIMEOUT_MS });

    return result.code === 0 ? parseOutputProbe(result.stdout) : null;
  }

  /**
   * Remotion part of `/health`:
   * - `remotion`: version of `@remotion/renderer` (from the child's `--version`), null when it cannot be read;
   * - `remotion_bundle`: SHA-256 of the bundle content (`bundleContentHash()` of REMOTION_BUNDLE_DIR, computed on
   *   the first `/health`), null when the bundle (its `index.html`) is missing;
   * - `ok` (reported as `remotion_ok`): both are there and the image's headless shell is configured; `problem`
   *   (`remotion_problem`) says what is missing, null when ok;
   * - `stale` (`remotion_bundle_stale`): the bundle's `bundle.json` `source_sha256` differs from `sourceHash()` of
   *   the sources mounted at runtime (the image was not rebuilt after a change of `remotion/src` or the HTML
   *   templates; logged once); null when either is unknown.
   *
   * Cached for good once ok (the bundle is part of the image); otherwise reused for {@link MISSING_TOOL_CACHE_MS}.
   *
   * @returns {Promise<{ok: boolean, remotion: string|null, remotion_bundle: string|null, stale: boolean|null, problem: string|null}>}
   */
  async health() {
    if (this.healthCache && (this.healthCache.value.ok || this.now() < this.healthCache.expiresAt)) {
      return this.healthCache.value;
    }
    const [version, bundle, stale] = await Promise.all([this.version(), this.bundleHash(), this.bundleStale()]);
    const problems = [];
    if (!version) {
      problems.push('@remotion/renderer did not report a version');
    }
    if (!bundle) {
      problems.push(`no Remotion bundle (index.html) in ${this.config.remotionBundleDir}`);
    }
    if (!this.config.commands.chromium) {
      problems.push('no chrome-headless-shell configured (PRODUCER_HEADLESS_SHELL_PATH)');
    }
    const value = { ok: problems.length === 0, remotion: version, remotion_bundle: bundle, stale, problem: problems.length ? problems.join('; ') : null };
    if (stale === true && !this.healthCache?.value.stale) {
      this.logger.warn(`[renderer] the Remotion bundle in ${this.config.remotionBundleDir} was built from other sources than the mounted ones: rebuild the image (docker compose build renderer)`);
    }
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

  async bundleStale() {
    try {
      const manifest = JSON.parse(await readFile(path.join(this.config.remotionBundleDir, BUNDLE_MANIFEST), 'utf8'));
      if (typeof manifest?.source_sha256 !== 'string') {
        return null;
      }
      return manifest.source_sha256 !== await sourceHash(this.sourcesRoot);
    } catch {
      return null;
    }
  }
}
