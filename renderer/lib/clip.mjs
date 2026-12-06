import { createHash } from 'node:crypto';
import { lstat, mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BT709_ARGS, FILE_ONLY, num } from './assembly.mjs';
import { mirrorFolder } from './composition.mjs';
import { HttpError, invalid } from './errors.mjs';
import { ProcessFailed, describeFailure } from './hyperframes.mjs';
import { isInside } from './paths.mjs';
import { FORMAT_ONLY } from './probe.mjs';
import { runProcess } from './process.mjs';
import { FITTED_CLIP, MAX_CLIP_FRAMES, clipFit } from '../remotion/src/clip-fit.js';

/**
 * Character clip scenes (T18b §2; decision 104). Both engines play the clip through the same pre-render, so the
 * fitting is the service's, frame-exact and identical for HyperFrames and Remotion:
 *
 * 1. the clip (`variables.clip`, a `media/…` file of the scene folder) is probed with ffprobe and must have the
 *    `clip_frames` and `clip_fps` the request says (T18a sends what `POST /probe` answered); the fit is planned
 *    from those request values (`clip_frames / clip_fps`), the same numbers the HyperFrames page computes, so
 *    service and page never disagree at a boundary (T18g L4);
 * 2. the scene folder is copied with hard links into the job's work folder (`<work>/composition/`; nothing of the
 *    original folder changes);
 * 3. FFmpeg writes the fitted clip into that copy at {@link FITTED_CLIP}: slowed, trimmed or held on its last frame
 *    ({@link clipFit}), at the scene `fps`, scaled to cover and cropped to 1920×1080, exactly the scene's frames,
 *    no audio; its frame count and size are checked;
 * 4. for HyperFrames, the `<video>` placeholder `src="__CHARACTER_CLIP__"` of the copied page becomes
 *    `src="media/_fitted_clip.mp4"` (HyperFrames reads video sources from the static HTML and extracts their
 *    frames with FFmpeg; lint skips the placeholder in the template folder).
 *
 * The engine then renders the copy; the work folder (copy and fitted clip) is removed with the job.
 */

export const CLIP_TEMPLATE = 'character_clip';
/** The `<video>` source of the HyperFrames template before the service writes the fitted clip's path. */
export const CLIP_PLACEHOLDER = '__CHARACTER_CLIP__';
export const FRAME_WIDTH = 1920;
export const FRAME_HEIGHT = 1080;
const MEDIA = /^media\/[A-Za-z0-9_][A-Za-z0-9._-]*(\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;
/** `clip_fps` may differ from the probed rate by this much (ffprobe rates are reported with 3 decimals). */
const FPS_TOLERANCE = 0.0015;
/**
 * Disk the work folder of a clip scene needs beyond the fitted clip itself, per scene frame (T18g M2): the frames
 * HyperFrames extracts from the fitted clip into its cache (`HYPERFRAMES_EXTRACT_CACHE_DIR`, in the work folder),
 * with the fitted clip and the partial output on top. Measured peak of the work folder (tests/clip-integration.test.mjs,
 * README "Disk use"): 175–207 KB per scene frame for the smooth test clip, 994 KB (HyperFrames) and 749 KB (Remotion)
 * for a deliberately noisy one; the estimate is 1.5× the noisy worst case, so it errs on the side of refusing.
 */
export const CLIP_WORK_BYTES_PER_FRAME = 1_500_000;

/** Bytes a clip scene of `frames` frames may need in its work folder (see {@link CLIP_WORK_BYTES_PER_FRAME}). */
export function estimateClipWorkBytes(frames) {
  return Math.ceil(frames) * CLIP_WORK_BYTES_PER_FRAME;
}

const SOURCES = [fileURLToPath(import.meta.url), fileURLToPath(new URL('../remotion/src/clip-fit.js', import.meta.url))];
let clipFitHashPromise = null;

/**
 * sha256 (hex) of the two files that decide how a clip is fitted: this module (the FFmpeg arguments, the checks) and
 * `remotion/src/clip-fit.js` (the speed, trim and hold rule). `/health` reports it as `clip_fit`; Laravel puts it in
 * the input hash of a character clip scene, so a change of the fit invalidates the renders made with the old one
 * (T18g). Null when a file cannot be read. Computed once per process.
 */
export function clipFitHash() {
  clipFitHashPromise ??= (async () => {
    try {
      const hash = createHash('sha256');
      for (const file of SOURCES) {
        hash.update(path.basename(file)).update('\0').update(await readFile(file)).update('\0');
      }

      return hash.digest('hex');
    } catch {
      return null;
    }
  })();

  return clipFitHashPromise;
}

/**
 * `clip`, `clip_frames`, `clip_fps` of a character_clip request, checked (422 `invalid_value` otherwise).
 *
 * @param {Record<string, unknown>|null} variables
 * @returns {{clip: string, clipFrames: number, clipFps: number}}
 */
export function clipVariables(variables) {
  const v = variables ?? {};
  const clip = typeof v.clip === 'string' ? v.clip.trim() : '';
  if (!MEDIA.test(clip) || clip.split('/').includes('..') || clip === FITTED_CLIP) {
    throw invalid('invalid_value', `variables.clip must be a media/… file of the scene folder (not ${FITTED_CLIP}), e.g. media/clip.mp4`);
  }
  const clipFrames = v.clip_frames;
  if (!Number.isInteger(clipFrames) || clipFrames < 1 || clipFrames > MAX_CLIP_FRAMES) {
    throw invalid('invalid_value', `variables.clip_frames must be an integer between 1 and ${MAX_CLIP_FRAMES} (the frames of POST /probe)`);
  }
  const clipFps = v.clip_fps;
  if (typeof clipFps !== 'number' || !Number.isFinite(clipFps) || clipFps <= 0 || clipFps > 240) {
    throw invalid('invalid_value', 'variables.clip_fps must be a number above 0 and at most 240 (the fps of POST /probe)');
  }

  return { clip, clipFrames, clipFps };
}

/**
 * FFmpeg arguments of the fitted clip (argument array; the graph holds only validated numbers). The clip is opened
 * through `-format_whitelist` (mp4/mov/matroska/webm only) and `-map 0:<streamIndex>` takes the video stream the
 * probe found (not "the first video", which may be an attached picture). `scale=iw*sar:ih` makes the pixels square
 * first, `setpts` slows the clip (speed ≤ 1), `fps` resamples it to the scene rate, the second scale + crop cover
 * 1920×1080 and convert the colours to BT.709 limited range (whatever the clip says it is), `tpad` clones the last
 * frame for the hold (and for a rounding frame at the end of a slowed clip), `-frames:v` cuts exactly `frames`
 * frames. Intermediate quality (CRF 12, no B-frames, BT.709 tags like the scenes), no audio, no subtitles, no data.
 *
 * @param {string} input absolute clip path
 * @param {string} output absolute path of the fitted clip
 * @param {{speed: number, frames: number, fps: number, streamIndex: number}} plan
 */
export function fitClipArgs(input, output, { speed, frames, fps, streamIndex }) {
  if (!(speed > 0 && speed <= 1) || !Number.isInteger(frames) || frames < 1 || !Number.isInteger(fps) || fps < 1) {
    throw new RangeError('fitClipArgs: speed in (0, 1], frames and fps positive integers');
  }
  if (!Number.isInteger(streamIndex) || streamIndex < 0) {
    throw new RangeError('fitClipArgs: streamIndex is the probed video stream index (a whole number of at least 0)');
  }
  const filters = [
    speed === 1 ? 'setpts=PTS-STARTPTS' : `setpts=(PTS-STARTPTS)/${num(speed)}`,
    `fps=${fps}`,
    'scale=iw*sar:ih',
    `scale=${FRAME_WIDTH}:${FRAME_HEIGHT}:force_original_aspect_ratio=increase:flags=lanczos:in_color_matrix=auto:out_color_matrix=bt709:out_range=tv`,
    `crop=${FRAME_WIDTH}:${FRAME_HEIGHT}`,
    'setsar=1',
    `tpad=stop_mode=clone:stop_duration=${num(frames / fps + 1)}`,
    'format=yuv420p',
  ];

  return [
    '-hide_banner', '-nostdin', '-y', '-nostats', '-v', 'error',
    ...FILE_ONLY, ...FORMAT_ONLY, '-i', input,
    '-map', `0:${streamIndex}`, '-an', '-sn', '-dn',
    '-vf', filters.join(','),
    '-frames:v', String(frames), '-fps_mode', 'passthrough',
    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '12', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-bf', '0', '-g', String(fps),
    ...BT709_ARGS,
    '-f', 'mp4', output,
  ];
}

/**
 * Writes the fitted clip's path over the placeholder of a copied HyperFrames page. The page must have exactly one
 * `src="__CHARACTER_CLIP__"`.
 */
export function withFittedSource(html) {
  const placeholder = `src="${CLIP_PLACEHOLDER}"`;
  const found = html.split(placeholder).length - 1;
  if (found !== 1) {
    throw invalid('invalid_template', `a character_clip page must have exactly one ${placeholder} (found ${found})`);
  }

  return html.replace(placeholder, `src="${FITTED_CLIP}"`);
}

export class ClipFitter {
  /**
   * @param {{ffmpeg: string[], prober: import('./probe.mjs').MediaProber}} options
   */
  constructor({ ffmpeg, prober }) {
    this.ffmpeg = ffmpeg;
    this.prober = prober;
  }

  /**
   * The clip of a request: variables checked, file inside the composition folder (a regular file, not a symlink:
   * the folder was already walked for symlinks), probed, and its frames and rate equal to the request's. Used at
   * submit (422, nothing queued; `limited: true` takes a PROBE_CONCURRENCY slot, 503 when none is free) and again
   * when the job starts (no slot).
   *
   * @param {{compositionDir: string, variables: Record<string, unknown>|null, signal?: AbortSignal, limited?: boolean}} input
   */
  async check({ compositionDir, variables, signal, limited = false }) {
    const wanted = clipVariables(variables);
    const source = path.join(compositionDir, ...wanted.clip.split('/'));
    if (!isInside(compositionDir, source)) {
      throw invalid('path_escape', 'variables.clip must be inside the scene folder');
    }
    const info = await lstat(source).catch((error) => (['ENOENT', 'ENOTDIR'].includes(error.code) ? null : Promise.reject(error)));
    if (info === null) {
      throw invalid('not_found', `variables.clip does not exist in the scene folder: ${wanted.clip}`);
    }
    if (info.isSymbolicLink() || !info.isFile()) {
      throw invalid(info.isSymbolicLink() ? 'path_escape' : 'invalid_path', `variables.clip must be a regular file: ${wanted.clip}`);
    }
    const probe = await this.prober.probe(source, { signal, label: 'variables.clip', limited });
    if (probe.frames !== wanted.clipFrames || Math.abs(probe.fps - wanted.clipFps) > FPS_TOLERANCE) {
      throw invalid(
        'clip_mismatch',
        `variables.clip has ${probe.frames} frames at ${probe.fps} fps; the request says clip_frames ${wanted.clipFrames}, clip_fps ${wanted.clipFps} (probe the clip again)`,
      );
    }

    return { source, probe, ...wanted };
  }

  /**
   * Copies the scene folder into `targetDir` and writes the fitted clip there (see the module comment).
   *
   * @param {{compositionDir: string, targetDir: string, variables: Record<string, unknown>|null, sceneFrames: number, fps: number, page?: string|null, timeoutMs: number, signal?: AbortSignal, log?: (tail: string[]) => void, assertSpace?: ((bytes: number) => Promise<void>)|null}} input
   *   `page`: the composition file (relative POSIX path) whose placeholder gets the fitted path (HyperFrames);
   *   null for Remotion (its template reads {@link FITTED_CLIP} directly);
   *   `assertSpace`: called once the clip is fitted with the bytes the rest of the scene may need
   *   ({@link estimateClipWorkBytes}); it throws (507) when the disk cannot take them
   * @returns {Promise<{dir: string, plan: NonNullable<ReturnType<typeof clipFit>>, probe: object, fittedBytes: number}>}
   */
  async stage({ compositionDir, targetDir, variables, sceneFrames, fps, page = null, timeoutMs, signal, log = () => {}, assertSpace = null }) {
    const started = Date.now();
    const { source, probe, clipFrames, clipFps } = await this.check({ compositionDir, variables, signal });
    // The request's numbers (already checked against the probe), not the probe's: the HyperFrames page and Laravel
    // use `clip_frames / clip_fps` too, so the three agree at the 0.8 and 1.0 boundaries.
    const plan = clipFit({ clipFrames, clipFps, sceneS: sceneFrames / fps });

    await rm(targetDir, { recursive: true, force: true });
    // The copy leaves out the service's own files: `_vendor/` (written into the copy afterwards) and an old fitted clip.
    await mirrorFolder(compositionDir, targetDir, { skip: ['_vendor', FITTED_CLIP] });
    await mkdir(path.join(targetDir, 'media'), { recursive: true });

    const target = path.join(targetDir, ...FITTED_CLIP.split('/'));
    const partial = `${target}.partial.mp4`;
    const remaining = timeoutMs - (Date.now() - started);
    if (remaining <= 0) {
      throw new ProcessFailed('fit clip: timed out', []);
    }
    const result = await runProcess(this.ffmpeg, fitClipArgs(source, partial, { speed: plan.speed, frames: sceneFrames, fps, streamIndex: probe.streamIndex }), { timeoutMs: remaining, signal });
    const tail = result.tail.map((line) => `[fit] ${line}`);
    log(tail);
    if (result.code !== 0) {
      throw new ProcessFailed(describeFailure('fit clip', result), tail);
    }
    const fitted = await this.prober.probe(partial, { signal, label: 'the fitted clip' }).catch((error) => {
      throw error instanceof HttpError ? new ProcessFailed(`fit clip: ${error.message}`, tail) : error;
    });
    if (fitted.frames !== sceneFrames || fitted.width !== FRAME_WIDTH || fitted.height !== FRAME_HEIGHT || fitted.hasAudio) {
      throw Object.assign(
        new ProcessFailed(`fit clip: the fitted clip has ${fitted.frames} frames at ${fitted.width}x${fitted.height}${fitted.hasAudio ? ' with audio' : ''}; `
          + `${sceneFrames} frames at ${FRAME_WIDTH}x${FRAME_HEIGHT} without audio expected`, tail),
        { code: 'frame_mismatch' },
      );
    }
    await rename(partial, target);
    const fittedBytes = (await lstat(target)).size;
    // The fit has already used disk: check again that the frames the engine will extract still fit (T18g M2).
    await assertSpace?.(estimateClipWorkBytes(sceneFrames));

    if (page) {
      const file = path.join(targetDir, ...page.split('/'));
      const html = withFittedSource(await readFile(file, 'utf8'));
      // The copied page is a hard link to the original: replace it, never write through it.
      await rm(file);
      await writeFile(file, html);
    }

    return { dir: targetDir, plan, probe, fittedBytes };
  }
}
