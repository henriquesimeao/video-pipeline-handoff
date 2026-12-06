import { invalid } from './errors.mjs';
import { normaliseRelative } from './paths.mjs';

/**
 * Request validation and HyperFrames CLI arguments. Every value ends up as its own argument of an argument
 * array (no shell); variables never travel on the command line: they go to a JSON file
 * (`--variables-file`) or, for snapshots, into the staged page.
 */

export const QUALITIES = ['draft', 'looks', 'delivery', 'standard', 'high'];
export const ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/;
const BITRATE_PATTERN = /^[1-9][0-9]{0,5}(\.[0-9]{1,3})?[kKmM]?$/;
const MAX_SNAPSHOTS = 50;
const MAX_SECONDS = 86_400;

const RENDER_FIELDS = ['id', 'engine', 'composition_dir', 'composition', 'output', 'fps', 'quality', 'workers', 'video_bitrate', 'variables'];
const REMOTION_FIELDS = ['id', 'engine', 'template', 'composition_dir', 'output', 'fps', 'frames', 'quality', 'video_bitrate', 'variables'];
const SNAPSHOT_FIELDS = ['composition_dir', 'composition', 'at', 'output_dir', 'variables'];

/** Render engines of `POST /renders` (decision 102); a request without `engine` is HyperFrames. */
export const ENGINES = ['hyperframes', 'remotion'];
/** Scene templates the Remotion bundle has (same keys and variables as the HyperFrames templates). `lottie` and
 * `generated_animation` are HyperFrames only (decisions 107, 108). */
export const REMOTION_TEMPLATES = ['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip'];
/** Default `video_bitrate` of a Remotion scene: the same intermediate bitrate T14c sends for HyperFrames scenes. */
export const REMOTION_DEFAULT_BITRATE = '20M';
/** `variables.duration_s` may differ from `frames / fps` by at most this (1 µs; T14c writes 6 decimals). */
export const DURATION_TOLERANCE_S = 1e-6;

function rejectUnknown(body, allowed) {
  const unknown = Object.keys(body).filter((key) => !allowed.includes(key));
  if (unknown.length > 0) {
    throw invalid('unknown_field', `unknown field(s): ${unknown.join(', ')}`);
  }
}

export function validId(value) {
  return typeof value === 'string' && ID_PATTERN.test(value);
}

function integer(value, field, min, max, fallback) {
  if (value === undefined || value === null) {
    return fallback;
  }
  if (!Number.isInteger(value) || value < min || value > max) {
    throw invalid('invalid_value', `${field} must be an integer between ${min} and ${max}`);
  }

  return value;
}

/** Keys that would change an object's prototype when the variables are merged (`Object.assign`, a JS literal). */
export const FORBIDDEN_KEYS = ['__proto__', 'constructor', 'prototype'];

/**
 * Refuses {@link FORBIDDEN_KEYS} at any depth (iterative walk: the body is at most 1 MB, but may be deeply nested).
 */
function assertSafeKeys(value) {
  const pending = [value];
  while (pending.length > 0) {
    const current = pending.pop();
    if (current === null || typeof current !== 'object') {
      continue;
    }
    if (!Array.isArray(current)) {
      const forbidden = Object.keys(current).find((key) => FORBIDDEN_KEYS.includes(key));
      if (forbidden !== undefined) {
        throw invalid('invalid_value', `variables must not use the key "${forbidden}" (${FORBIDDEN_KEYS.join(', ')} are refused)`);
      }
    }
    for (const child of Object.values(current)) {
      if (child !== null && typeof child === 'object') {
        pending.push(child);
      }
    }
  }
}

function variablesOf(value) {
  if (value === undefined || value === null) {
    return null;
  }
  if (typeof value !== 'object' || Array.isArray(value)) {
    throw invalid('invalid_value', 'variables must be a JSON object');
  }
  assertSafeKeys(value);

  return value;
}

/**
 * Composition file relative to the composition folder (default `index.html`), `.html` only.
 */
function compositionFile(value) {
  if (value === undefined || value === null) {
    return 'index.html';
  }
  const normalised = normaliseRelative(value, 'composition');
  if (!normalised.endsWith('.html')) {
    throw invalid('invalid_value', 'composition must be an .html file inside composition_dir');
  }

  return normalised;
}

/**
 * `engine` of a render body: `hyperframes` when absent or null.
 */
export function engineOf(body) {
  const engine = body.engine ?? 'hyperframes';
  if (!ENGINES.includes(engine)) {
    throw invalid('invalid_value', `engine must be one of ${ENGINES.join(', ')}`);
  }

  return engine;
}

/** Checks shared by both engines: id, output (.mp4), quality, video_bitrate. Returns the normalised output. */
function commonRenderFields(body) {
  if (!validId(body.id)) {
    throw invalid('invalid_id', 'id must match ' + ID_PATTERN.source);
  }
  const output = normaliseRelative(body.output, 'output');
  if (!output.endsWith('.mp4')) {
    throw invalid('invalid_value', 'output must be an .mp4 file');
  }
  if (body.quality !== undefined && body.quality !== null && !QUALITIES.includes(body.quality)) {
    throw invalid('invalid_value', `quality must be one of ${QUALITIES.join(', ')}`);
  }
  if (body.video_bitrate !== undefined && body.video_bitrate !== null
    && (typeof body.video_bitrate !== 'string' || !BITRATE_PATTERN.test(body.video_bitrate))) {
    throw invalid('invalid_value', 'video_bitrate must look like 8M or 8000k');
  }

  return output;
}

/**
 * `POST /renders` body of either engine. A HyperFrames body (no `engine`, or `"hyperframes"`) parses exactly as
 * before; a Remotion body goes through {@link parseRemotionRequest} and carries `engine: "remotion"`.
 *
 * @param {Record<string, unknown>} body
 * @param {{workers: number}} defaults
 */
export function parseRenderRequest(body, defaults) {
  if (engineOf(body) === 'remotion') {
    return parseRemotionRequest(body);
  }
  rejectUnknown(body, RENDER_FIELDS);
  const output = commonRenderFields(body);

  return {
    id: body.id,
    compositionDir: normaliseRelative(body.composition_dir, 'composition_dir'),
    composition: compositionFile(body.composition),
    output,
    fps: integer(body.fps, 'fps', 1, 240, 30),
    quality: body.quality ?? null,
    workers: integer(body.workers, 'workers', 1, 24, defaults.workers),
    videoBitrate: body.video_bitrate ?? null,
    variables: variablesOf(body.variables),
  };
}

/**
 * `hyperframes render` arguments. Paths are absolute (already checked against MEDIA_ROOT), so the positional
 * folder never starts with `-`. Values use the `--name=value` form (the CLI's own syntax), so no value can
 * be read as another option.
 *
 * @param {ReturnType<typeof parseRenderRequest>} request
 * @param {{compositionDir: string, output: string, variablesFile: string|null}} paths
 */
export function renderArgs(request, paths) {
  const args = [
    'render', paths.compositionDir,
    `--composition=${request.composition}`,
    `--output=${paths.output}`,
    '--format=mp4',
    `--fps=${request.fps}`,
    `--workers=${request.workers}`,
    // Software GL: no GPU probe in the container, same pixels on every run.
    '--no-browser-gpu',
  ];
  if (request.quality) {
    args.push(`--quality=${request.quality}`);
  }
  if (request.videoBitrate) {
    args.push(`--video-bitrate=${request.videoBitrate}`);
  }
  if (paths.variablesFile) {
    args.push(`--variables-file=${paths.variablesFile}`);
  }

  return args;
}

/**
 * Remotion composition id of a template key: Remotion ids allow only letters, digits and `-`
 * (`labeled_diagram` → `labeled-diagram`).
 */
export function remotionCompositionId(template) {
  return template.replace(/_/g, '-');
}

/**
 * `POST /renders` body with `engine: "remotion"` (T16a §3):
 * `{id, engine, template, composition_dir, output, fps?, frames, quality?, video_bitrate?, variables?}`.
 * `composition` and `workers` do not apply and are refused as unknown fields. `variables.duration_s`, when
 * given, must equal `frames / fps` within {@link DURATION_TOLERANCE_S} (the templates take the length from
 * `frames`, as the HyperFrames ones take it from the root `data-duration`).
 *
 * @param {Record<string, unknown>} body
 */
export function parseRemotionRequest(body) {
  rejectUnknown(body, REMOTION_FIELDS);
  const output = commonRenderFields(body);
  if (typeof body.template !== 'string' || !REMOTION_TEMPLATES.includes(body.template)) {
    throw invalid('unknown_template', `template must be one of ${REMOTION_TEMPLATES.join(', ')}`);
  }
  const fps = integer(body.fps, 'fps', 1, 240, 30);
  if (body.frames === undefined || body.frames === null) {
    throw invalid('invalid_value', 'frames is required for engine remotion');
  }
  const frames = integer(body.frames, 'frames', 1, MAX_SECONDS * fps, null);
  const variables = variablesOf(body.variables) ?? {};
  if (variables.duration_s !== undefined && variables.duration_s !== null) {
    const raw = variables.duration_s;
    const seconds = typeof raw === 'string' && raw.trim() !== '' ? Number(raw) : raw;
    const expected = frames / fps;
    if (typeof seconds !== 'number' || !Number.isFinite(seconds) || Math.abs(seconds - expected) > DURATION_TOLERANCE_S + 1e-12) {
      throw invalid('duration_mismatch', `variables.duration_s must equal frames / fps = ${Number(expected.toFixed(6))} s (within 1 µs); got ${JSON.stringify(raw)}`);
    }
  }

  return {
    id: body.id,
    engine: 'remotion',
    template: body.template,
    compositionDir: normaliseRelative(body.composition_dir, 'composition_dir'),
    output,
    fps,
    frames,
    quality: body.quality ?? null,
    videoBitrate: body.video_bitrate ?? REMOTION_DEFAULT_BITRATE,
    variables,
  };
}

/**
 * Encoder settings of a Remotion scene by `quality`: `draft` trades quality for speed; every other value (and
 * none) gives the intermediate quality of the HyperFrames scenes (`quality: high`).
 */
export function remotionEncoding(quality) {
  return quality === 'draft' ? { x264Preset: 'veryfast', jpegQuality: 80 } : { x264Preset: 'medium', jpegQuality: 95 };
}

/**
 * The job file the Remotion child (`bin/remotion-render.mjs`) reads. Variables travel in this file only,
 * never on a command line.
 *
 * @param {ReturnType<typeof parseRemotionRequest>} request
 * @param {{bundleDir: string, compositionDir: string, output: string, browserExecutable: string|null, concurrency: number, timeoutMs: number}} paths
 */
export function remotionJob(request, paths) {
  const encoding = remotionEncoding(request.quality);

  return {
    serve_url: paths.bundleDir,
    composition: remotionCompositionId(request.template),
    composition_dir: paths.compositionDir,
    output: paths.output,
    fps: request.fps,
    frames: request.frames,
    video_bitrate: request.videoBitrate,
    x264_preset: encoding.x264Preset,
    jpeg_quality: encoding.jpegQuality,
    concurrency: paths.concurrency,
    browser_executable: paths.browserExecutable,
    timeout_ms: paths.timeoutMs,
    variables: request.variables,
  };
}

/**
 * Arguments of the Remotion child: one subcommand and the absolute path of its job file (`--name=value`, so the
 * value can never be read as another option).
 */
export function remotionArgs(jobFile) {
  return ['render', `--job=${jobFile}`];
}

/**
 * `ffmpegOverride` of the Remotion child (both the `pre-stitcher` and the `stitcher` FFmpeg calls): removes
 * Remotion's forced `-video_track_timescale 90000`, so the MP4 muxer picks its default time base (1/15360 at
 * 30 fps), the same as the HyperFrames scenes. `/assemblies` joins scenes with the FFmpeg concat demuxer, which
 * needs every input on the same time base: measured with 90000, a 127-frame HyperFrames scene + a 50-frame
 * Remotion scene became 1037 frames (`frame_mismatch`). Remotion's other encoder settings (B-frames included)
 * are kept: with the time base fixed, the mixed concat is exact either way.
 *
 * @param {string[]} args
 * @returns {string[]}
 */
export function remotionFfmpegArgs(args) {
  const result = [];
  for (let index = 0; index < args.length; index += 1) {
    if (args[index] === '-video_track_timescale') {
      index += 1;
      continue;
    }
    result.push(args[index]);
  }

  return result;
}

/**
 * Name HyperFrames gives a still with `--keep` (`at-1.5s.png`), as in its `formatSnapshotTimestamp`.
 */
export function snapshotFileName(seconds) {
  return `at-${Number(seconds.toFixed(3))}s.png`;
}

/**
 * @param {Record<string, unknown>} body
 */
export function parseSnapshotRequest(body) {
  rejectUnknown(body, SNAPSHOT_FIELDS);
  const composition = compositionFile(body.composition);
  if (composition !== 'index.html') {
    // `hyperframes snapshot` 0.10.15 always opens the folder's index.html.
    throw invalid('invalid_value', 'snapshots support only index.html as composition');
  }
  if (!Array.isArray(body.at) || body.at.length === 0 || body.at.length > MAX_SNAPSHOTS) {
    throw invalid('invalid_value', `at must be a list of 1 to ${MAX_SNAPSHOTS} times in seconds`);
  }
  const names = new Set();
  for (const time of body.at) {
    if (typeof time !== 'number' || !Number.isFinite(time) || time < 0 || time > MAX_SECONDS) {
      throw invalid('invalid_value', `at must contain numbers between 0 and ${MAX_SECONDS}`);
    }
    const name = snapshotFileName(time);
    if (names.has(name)) {
      throw invalid('invalid_value', 'at must not repeat a time (times must be at least 1 ms apart)');
    }
    names.add(name);
  }

  return {
    compositionDir: normaliseRelative(body.composition_dir, 'composition_dir'),
    at: body.at,
    outputDir: normaliseRelative(body.output_dir, 'output_dir'),
    variables: variablesOf(body.variables),
  };
}

/**
 * `POST /lint` body (T24b): `{composition_dir}` only.
 *
 * @param {Record<string, unknown>} body
 */
export function parseLintRequest(body) {
  rejectUnknown(body, ['composition_dir']);

  return { compositionDir: normaliseRelative(body.composition_dir, 'composition_dir') };
}

/**
 * `hyperframes snapshot` arguments. `--keep` is required: without it HyperFrames clears the output folder.
 *
 * @param {ReturnType<typeof parseSnapshotRequest>} request
 * @param {{compositionDir: string, outputDir: string}} paths
 */
export function snapshotArgs(request, paths) {
  return [
    'snapshot', paths.compositionDir,
    `--at=${request.at.map((time) => String(Number(time.toFixed(3)))).join(',')}`,
    `--output=${paths.outputDir}`,
    '--keep',
    '--no-end',
    '--no-browser-gpu',
  ];
}
