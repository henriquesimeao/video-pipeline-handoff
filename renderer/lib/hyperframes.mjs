import { randomUUID } from 'node:crypto';
import { lstat, mkdir, readFile, rename, rm, stat, statfs, unlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { renderArgs, snapshotArgs, snapshotFileName } from './args.mjs';
import { CLIP_TEMPLATE, ClipFitter } from './clip.mjs';
import { VENDOR_DIR, assertOwnVendor, compositionDurationSeconds, compositionIdOf, framesForDuration, injectVariables, installVendor, mirrorFolder, stageWithVariables, variablesScript } from './composition.mjs';
import { MULTI_WORKER_MAX_SECONDS } from './config.mjs';
import { HttpError, invalid } from './errors.mjs';
import {
  MAX_PAGE_BYTES, PageErrors, assertGeneratedComposition, checkGeneratedFolder, checkGeneratedPage, generatedTempMessage, generatedTimeoutMessage, generatedTimeoutMs,
  insertAfterGuard, isGeneratedComposition, lintFindings, pageSizeFinding, watchGeneratedTemp,
} from './generated.mjs';
import { LOTTIE_TEMPLATE, checkLottieScene } from './lottie.mjs';
import { SERVICE_DIR, STAGING_DIR, assertNoSymlinks, assertNotSymlink, isInside } from './paths.mjs';
import { MediaProber } from './probe.mjs';
import { runProcess } from './process.mjs';
import { WORK_DIR } from './queue.mjs';
import { DOTLOTTIE_FILES, THREE_FILES, VendorVersions } from './vendor.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const VERSION_TIMEOUT_MS = 15_000;
/** How long a `/health` answer with a missing tool is reused before the tools are asked again. */
export const MISSING_TOOL_CACHE_MS = 60_000;
/** Default GENERATED_TEMP_MAX_MB (256 MB) when the config does not set it (tests). */
const DEFAULT_GENERATED_TEMP_MAX_BYTES = 256 * 1024 * 1024;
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
   * @param {{paths: import('./paths.mjs').MediaPaths, config: ReturnType<typeof import('./config.mjs').loadConfig>, freeBytes?: (dir: string) => Promise<number>, now?: () => number, clips?: ClipFitter}} options
   */
  constructor({ paths, config, freeBytes: measure = freeBytes, now = Date.now, clips = null }) {
    this.paths = paths;
    this.config = config;
    this.serviceDir = paths.reservedPath(SERVICE_DIR);
    this.stagingDir = paths.reservedPath(STAGING_DIR);
    this.measureFree = measure;
    this.now = now;
    this.versionsCache = null;
    this.vendorVersions = new VendorVersions({ now });
    this.clips = clips ?? new ClipFitter({
      ffmpeg: config.commands.ffmpeg,
      prober: new MediaProber({ ffprobe: config.commands.ffprobe, timeoutMs: config.probeTimeoutMs }),
    });
  }

  /**
   * Version of the dotLottie files in the image (`DOTLOTTIE_DIR`, decision 107), or null when they are missing or
   * do not match their manifest. `/health` reports it as `dotlottie`; Laravel puts it in the hash of lottie scenes.
   *
   * @returns {Promise<string|null>}
   */
  dotlottieVersion() {
    return this.vendorVersions.get(this.config.dotlottieDir ?? null, DOTLOTTIE_FILES);
  }

  /**
   * Version of the three.js files in the image (`THREE_DIR`, T24b), or null when they are missing or do not match
   * their manifest. `/health` reports it as `three`; generated_animation pages need it.
   *
   * @returns {Promise<string|null>}
   */
  threeVersion() {
    return this.vendorVersions.get(this.config.threeDir ?? null, THREE_FILES);
  }

  /**
   * Checks of a generated_animation scene (lib/generated.mjs): the page shape and the folder (422
   * `invalid_composition`), a `_vendor/` holding only what the service writes, and the three.js files of the image
   * (503 `engine_unavailable` without them). Returns the vendor options of {@link installVendor}.
   */
  async checkGenerated(compositionDir, composition, page) {
    await assertGeneratedComposition({ dir: compositionDir, composition, html: page });
    await assertOwnVendor(compositionDir, { three: true, exclusive: true });
    if (!await this.threeVersion()) {
      throw new HttpError(503, 'engine_unavailable', 'three.js is not available in the renderer image (no verified files in THREE_DIR); generated_animation scenes cannot render');
    }

    return { threeDir: this.config.threeDir };
  }

  /** Deadline (ms) of one render, snapshot or lint of a generated page (T24c M1; lib/generated.mjs). */
  generatedTimeout(html) {
    return generatedTimeoutMs(String(html), this.config);
  }

  /** GENERATED_TEMP_MAX_MB in bytes (T24e M-C). */
  generatedTempLimit() {
    return this.config.generatedTempMaxBytes ?? DEFAULT_GENERATED_TEMP_MAX_BYTES;
  }

  /**
   * The watched temp folder (TMPDIR) of one render, snapshot or lint of a generated page ({@link watchGeneratedTemp}):
   * `dir` is inside the job's work folder or next to the staged copy, and removed with it.
   */
  generatedTemp(dir, signal) {
    return watchGeneratedTemp({ dir, limitBytes: this.generatedTempLimit(), intervalMs: this.config.generatedTempCheckMs ?? 2000, signal });
  }

  /**
   * The copy of a generated scene that HyperFrames works on (T24c): the folder mirrored with hard links into
   * `targetDir` without its `_vendor/` and `index.html`, the page written from `page` (the bytes that passed the shape
   * rules, so the page checked is the page rendered), and the service's `_vendor/` (GSAP + three.js) installed there.
   * The scene folder itself is never changed, and whatever HyperFrames creates (`.hyperframes/`) stays in the copy.
   *
   * @param {string} compositionDir absolute, checked
   * @param {string} targetDir absolute, removed by the caller
   * @param {string|Buffer} page
   */
  async stageGenerated(compositionDir, targetDir, page) {
    await mirrorFolder(compositionDir, targetDir, { skip: [VENDOR_DIR, 'index.html'] });
    await writeFile(path.join(targetDir, 'index.html'), page);
    await installVendor(targetDir, this.config.gsapFile, { threeDir: this.config.threeDir });

    return targetDir;
  }

  /**
   * Vendor options of {@link installVendor} for a page: a generated_animation page (checked with
   * {@link checkGenerated} first) gets `_vendor/three/`; a `lottie` page (checked with {@link checkLottieScene})
   * `_vendor/dotlottie/`. A folder with a `guard.js` is always a generated page, whatever its root says.
   */
  async vendorFor(html, compositionDir, variables, composition = 'index.html', page = html) {
    if (await isGeneratedComposition(compositionDir, html)) {
      // `page` is the raw file (T24g M3): the shape rules read its bytes, so invalid UTF-8 is refused on every path.
      return this.checkGenerated(compositionDir, composition, page);
    }
    if (compositionIdOf(html) !== LOTTIE_TEMPLATE) {
      return {};
    }
    await checkLottieScene({ compositionDir, variables, dotlottieVersion: await this.dotlottieVersion() });
    await assertOwnVendor(compositionDir, { dotlottie: true });

    return { dotlottieDir: this.config.dotlottieDir };
  }

  /**
   * Scene frames of a character_clip page (T18b): the frames HyperFrames renders for its root `data-duration`.
   *
   * @throws {HttpError} 422 `invalid_template` without a valid root `data-duration`
   */
  clipSceneFrames(html, fps) {
    const seconds = compositionDurationSeconds(html);
    if (seconds === null) {
      throw invalid('invalid_template', 'a character_clip page needs a root data-duration (the scene length)');
    }

    return framesForDuration(seconds, fps);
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
   * `extraBytes` (a character clip scene, after the clip is fitted) is added to the MEDIA_ROOT requirement: the
   * work folder is there and the engine is about to fill it with the clip's frames (T18g M2).
   */
  async assertFreeSpace(extraBytes = 0) {
    const required = this.config.minFreeGb * GB;
    if (!(required > 0)) {
      return;
    }
    for (const [label, dir] of [['MEDIA_ROOT', this.paths.root], ['the temp dir', this.config.tempDir]]) {
      const extra = label === 'MEDIA_ROOT' ? extraBytes : 0;
      const free = await this.measureFree(dir);
      if (free < required + extra) {
        throw new HttpError(
          507,
          'insufficient_storage',
          `not enough free disk space on ${label}: ${(free / GB).toFixed(1)} GB free, at least ${this.config.minFreeGb} GB required (RENDER_MIN_FREE_GB)`
            + (extra > 0 ? ` plus ~${(extra / GB).toFixed(1)} GB for the frames of the character clip` : ''),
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
    const { dir, file } = await this.composition(request.compositionDir, request.composition);
    await this.assertWorkers(request, file);
    const page = await readFile(file);
    const html = page.toString('utf8');
    const generated = await isGeneratedComposition(dir, html);
    if (!generated && compositionIdOf(html) === CLIP_TEMPLATE) {
      this.clipSceneFrames(html, request.fps);
      await this.clips.check({ compositionDir: dir, variables: request.variables, limited: true });
    }
    await this.vendorFor(html, dir, request.variables, request.composition, page);
    await this.paths.writable(request.output, 'output');
  }

  /**
   * Runs one render job (called by the queue). HyperFrames writes into the job's own work folder
   * (`renders/.service/<id>/work/`); the MP4 is moved over `output` only when it succeeded, so `output` never
   * holds a half-written video, and an existing symlink at `output` is refused instead of written through.
   *
   * A `character_clip` page (root `data-composition-id`) renders from a copy of the folder in the work folder
   * with the fitted clip (lib/clip.mjs); its frame extraction cache lives there too (HYPERFRAMES_EXTRACT_CACHE_DIR),
   * so nothing of it outlives the job. Fitting and rendering share RENDER_TIMEOUT_S.
   *
   * @param {ReturnType<typeof import('./args.mjs').parseRenderRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async render(request, hooks) {
    const started = Date.now();
    let deadline = started + this.config.renderTimeoutMs;
    const { dir: compositionDir, file } = await this.composition(request.compositionDir, request.composition);
    await this.assertWorkers(request, file);
    const output = await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();
    const page = await readFile(file);
    const html = page.toString('utf8');
    const generated = await isGeneratedComposition(compositionDir, html);
    const clipScene = !generated && compositionIdOf(html) === CLIP_TEMPLATE;
    const sceneFrames = clipScene ? this.clipSceneFrames(html, request.fps) : null;
    let generatedLimit = null;
    if (generated) {
      // Checked again at job start, on the bytes that are then rendered (from a copy, below).
      await this.vendorFor(html, compositionDir, request.variables, request.composition, page);
      generatedLimit = this.generatedTimeout(html);
      deadline = Math.min(deadline, started + generatedLimit);
    } else if (!clipScene) {
      await installVendor(compositionDir, this.config.gsapFile, await this.vendorFor(html, compositionDir, request.variables, request.composition, page));
    }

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
      // RENDER_CONCURRENCY is the only limit; the CLI's own per-account lock would serialise our jobs.
      const env = { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' };
      let renderDir = compositionDir;
      if (generated) {
        renderDir = await this.stageGenerated(compositionDir, path.join(workDir, 'composition'), page);
      }
      if (clipScene) {
        const staged = await this.clips.stage({
          compositionDir,
          targetDir: path.join(workDir, 'composition'),
          variables: request.variables,
          sceneFrames,
          fps: request.fps,
          page: request.composition,
          timeoutMs: deadline - Date.now(),
          signal: hooks.signal,
          log: hooks.log,
          assertSpace: (bytes) => this.assertFreeSpace(bytes),
        });
        renderDir = staged.dir;
        await installVendor(renderDir, this.config.gsapFile);
        env.HYPERFRAMES_EXTRACT_CACHE_DIR = path.join(workDir, 'extract-cache');
      }
      const lines = [];
      // A generated page fails the job when it logs an error, even when the render itself finishes (T24b).
      const pageErrors = generated ? new PageErrors() : null;
      // Chrome's profile and HyperFrames' temporaries of a generated page live in the work folder (T24e M-C).
      const temp = generated ? await this.generatedTemp(path.join(workDir, 'tmp'), hooks.signal) : null;
      Object.assign(env, temp?.env ?? {});
      let result;
      let tempUse;
      try {
        result = await runProcess(this.config.commands.hyperframes, renderArgs(request, { compositionDir: renderDir, output: partial, variablesFile }), {
          timeoutMs: Math.max(1, deadline - Date.now()),
          signal: temp?.signal ?? hooks.signal,
          env,
          onLine: (line) => {
            lines.push(line);
            if (lines.length > 50) {
              lines.shift();
            }
            pageErrors?.push(line);
            hooks.log([...lines]);
            const value = progressFromLine(line);
            if (value !== null) {
              hooks.progress(value);
            }
          },
        });
      } finally {
        tempUse = await temp?.finish();
      }
      hooks.log(result.tail);
      if (tempUse?.exceeded) {
        throw new ProcessFailed(generatedTempMessage('the render', tempUse.bytes, this.generatedTempLimit()), result.tail);
      }

      if (generated && result.timedOut && generatedLimit <= this.config.renderTimeoutMs) {
        const pagePart = pageErrors.found() ? ` | ${pageErrors.message()}` : '';
        throw new ProcessFailed(`${generatedTimeoutMessage('the render', generatedLimit)}${pagePart}`, result.tail);
      }
      if (pageErrors?.found() && !result.timedOut && !result.aborted) {
        throw new ProcessFailed(pageErrors.message(), result.tail);
      }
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
   * Snapshot folder of a character_clip page: the fitted copy (lib/clip.mjs, at 30 fps) in `renders/.staging/<uuid>/`
   * with the variables injected and GSAP installed, plus a frame-cache folder next to it; `cleanup()` removes both.
   * A failed fit answers 500 `snapshot_failed` with its tail (a bad request is still 422).
   *
   * @returns {Promise<{dir: string, cacheDir: string, cleanup: () => Promise<void>}>}
   */
  async stageClipSnapshot(compositionDir, html, variables, deadline, signal) {
    const name = randomUUID();
    const dir = path.join(this.stagingDir, name);
    const cacheDir = path.join(this.stagingDir, `${name}-cache`);
    const cleanup = async () => {
      await rm(dir, { recursive: true, force: true });
      await rm(cacheDir, { recursive: true, force: true });
    };
    try {
      const fps = 30;
      await this.clips.stage({
        compositionDir,
        targetDir: dir,
        variables,
        sceneFrames: this.clipSceneFrames(html, fps),
        fps,
        page: 'index.html',
        timeoutMs: deadline - Date.now(),
        signal,
        assertSpace: (bytes) => this.assertFreeSpace(bytes),
      });
      const index = path.join(dir, 'index.html');
      const page = await readFile(index, 'utf8');
      await rm(index);
      await writeFile(index, variables && Object.keys(variables).length > 0 ? injectVariables(page, variables) : page);
      await installVendor(dir, this.config.gsapFile);
    } catch (error) {
      await cleanup();
      if (error instanceof ProcessFailed) {
        throw Object.assign(new HttpError(500, 'snapshot_failed', error.message), { tail: error.tail });
      }
      throw error;
    }

    return { dir, cacheDir, cleanup };
  }

  /**
   * `POST /lint {composition_dir}` (T24b): the shape rules of a generated page (lib/generated.mjs) plus
   * `hyperframes lint --json` on a copy of the folder in `renders/.staging/<uuid>/` with the service's `_vendor/`
   * (GSAP and three.js) installed; the original folder is not changed. Findings of HyperFrames come as
   * `hyperframes:<code>`; its warnings are `warnings` and never make `ok` false.
   *
   * @param {{compositionDir: string}} request
   * @param {AbortSignal} signal aborted when the client goes away
   * @returns {Promise<{ok: boolean, errors: import('./generated.mjs').Finding[], warnings: import('./generated.mjs').Finding[]}>}
   */
  async lint(request, signal) {
    const { dir, file } = await this.composition(request.compositionDir, 'index.html');
    const bytes = (await stat(file)).size;
    if (bytes > 4 * MAX_PAGE_BYTES) {
      // Not worth reading: refused on size alone.
      return { ok: false, errors: [pageSizeFinding(bytes)], warnings: [] };
    }
    const page = await readFile(file);
    const errors = [...checkGeneratedPage(page), ...await checkGeneratedFolder(dir)];
    const warnings = [];
    try {
      await assertOwnVendor(dir, { three: true, exclusive: true });
    } catch (error) {
      if (!(error instanceof HttpError) || error.status !== 422) {
        throw error;
      }
      errors.push({ rule: 'vendor_folder', message: error.message });
    }
    if (!await this.threeVersion()) {
      throw new HttpError(503, 'engine_unavailable', 'three.js is not available in the renderer image (no verified files in THREE_DIR); generated_animation pages cannot be linted');
    }

    const staged = path.join(this.stagingDir, randomUUID());
    const tempDir = `${staged}-tmp`;
    try {
      await this.stageGenerated(dir, staged, page);
      const limit = Math.min(this.generatedTimeout(page), this.config.snapshotTimeoutMs);
      const temp = await this.generatedTemp(tempDir, signal);
      let result;
      let tempUse;
      try {
        result = await runProcess(this.config.commands.hyperframes, ['lint', '--json', staged], {
          timeoutMs: limit,
          signal: temp.signal,
          env: { ...process.env, ...temp.env },
          stdoutLimit: 1024 * 1024,
        });
      } finally {
        tempUse = await temp.finish();
      }
      if (tempUse.exceeded) {
        errors.push({ rule: 'hyperframes_lint', message: generatedTempMessage('hyperframes lint', tempUse.bytes, this.generatedTempLimit()) });
      } else {
        const failure = result.timedOut ? generatedTimeoutMessage('hyperframes lint', limit) : describeFailure('hyperframes lint', result);
        const found = lintFindings(result, failure);
        errors.push(...found.errors);
        warnings.push(...found.warnings);
      }
    } finally {
      await rm(staged, { recursive: true, force: true });
      await rm(tempDir, { recursive: true, force: true });
    }

    return { ok: errors.length === 0, errors, warnings };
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
    const started = Date.now();
    let deadline = started + this.config.snapshotTimeoutMs;
    const { dir: compositionDir } = await this.composition(request.compositionDir, 'index.html');
    const outputDir = await this.paths.writable(request.outputDir, 'output_dir', { directory: true });
    await this.assertFreeSpace();
    const page = await readFile(path.join(compositionDir, 'index.html'));
    const html = page.toString('utf8');
    const generated = await isGeneratedComposition(compositionDir, html);
    const clipScene = !generated && compositionIdOf(html) === CLIP_TEMPLATE;
    let generatedLimit = null;
    if (generated) {
      await this.vendorFor(html, compositionDir, request.variables, 'index.html', page);
      generatedLimit = this.generatedTimeout(html);
      deadline = Math.min(deadline, started + generatedLimit);
    } else if (!clipScene) {
      await installVendor(compositionDir, this.config.gsapFile, await this.vendorFor(html, compositionDir, request.variables, 'index.html', page));
    }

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

    let staged = null;
    let temp = null;
    const env = { ...process.env };
    if (generated) {
      // Always a copy (T24c): variables go right after the guard script, never ahead of the CSP meta.
      const dir = path.join(this.stagingDir, randomUUID());
      const tempDir = `${dir}-tmp`;
      staged = {
        dir,
        cleanup: async () => {
          await rm(dir, { recursive: true, force: true });
          await rm(tempDir, { recursive: true, force: true });
        },
      };
      const withVariables = request.variables && Object.keys(request.variables).length > 0
        ? insertAfterGuard(html, variablesScript(request.variables))
        : page;
      try {
        await this.stageGenerated(compositionDir, dir, withVariables);
        temp = await this.generatedTemp(tempDir, signal);
      } catch (error) {
        await staged.cleanup();
        throw error;
      }
      Object.assign(env, temp.env);
    } else if (clipScene) {
      staged = await this.stageClipSnapshot(compositionDir, html, request.variables, deadline, signal);
      env.HYPERFRAMES_EXTRACT_CACHE_DIR = staged.cacheDir;
    } else if (request.variables && Object.keys(request.variables).length > 0) {
      staged = await stageWithVariables(compositionDir, this.stagingDir, request.variables);
    }

    let result;
    let tempUse;
    try {
      result = await runProcess(this.config.commands.hyperframes, snapshotArgs(request, { compositionDir: staged?.dir ?? compositionDir, outputDir }), {
        timeoutMs: Math.max(1, deadline - Date.now()),
        signal: temp?.signal ?? signal,
        env,
      });
    } finally {
      tempUse = await temp?.finish();
      await staged?.cleanup();
    }

    if (tempUse?.exceeded) {
      throw Object.assign(new HttpError(500, 'snapshot_failed', generatedTempMessage('the snapshot', tempUse.bytes, this.generatedTempLimit())), { tail: result.tail });
    }
    if (result.code !== 0) {
      const pageErrors = generated ? PageErrors.from(result.tail) : null;
      let message = pageErrors?.found() ? pageErrors.message() : describeFailure('hyperframes snapshot', result);
      if (generated && result.timedOut && generatedLimit <= this.config.snapshotTimeoutMs) {
        message = generatedTimeoutMessage('the snapshot', generatedLimit) + (pageErrors.found() ? ` | ${pageErrors.message()}` : '');
      }
      throw Object.assign(new HttpError(500, 'snapshot_failed', message), { tail: result.tail });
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
