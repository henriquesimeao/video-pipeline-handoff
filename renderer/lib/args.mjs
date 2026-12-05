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

const RENDER_FIELDS = ['id', 'composition_dir', 'composition', 'output', 'fps', 'quality', 'workers', 'video_bitrate', 'variables'];
const SNAPSHOT_FIELDS = ['composition_dir', 'composition', 'at', 'output_dir', 'variables'];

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
 * @param {Record<string, unknown>} body
 * @param {{workers: number}} defaults
 */
export function parseRenderRequest(body, defaults) {
  rejectUnknown(body, RENDER_FIELDS);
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
