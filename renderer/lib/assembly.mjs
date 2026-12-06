import { invalid } from './errors.mjs';
import { validId } from './args.mjs';
import { normaliseRelative } from './paths.mjs';

/**
 * `POST /assemblies` (T14a; decisions 68, 75, 90): request validation, FFmpeg argument arrays and parsers of
 * FFmpeg/ffprobe output. Pure functions: no I/O here (see assembler.mjs). Every value goes into its own
 * argument; filter graphs are built only from validated numbers and fixed labels (paths never enter a graph:
 * inputs are referenced by index, the scene list is a file the service writes itself).
 */

const FIELDS = [
  'id', 'scenes', 'scene_frames', 'narration', 'music', 'output', 'fps', 'video_bitrate', 'gop', 'loudness',
  'music_gain_db', 'duck', 'music_crossfade_ms', 'music_fade_out_ms',
];
const SCENE_FIELDS = ['path', 'frames'];
const LOUDNESS_FIELDS = ['integrated', 'true_peak', 'lra'];
const DUCK_FIELDS = ['reduction_db', 'attack_ms', 'release_ms'];
export const MAX_SCENES = 2000;
/** Most frames of one scene (4 h at 120 fps). */
export const MAX_SCENE_FRAMES = 1_728_000;
/** Every `output` lives below this folder (renders are the service's only output). */
export const OUTPUT_ROOT = 'renders';
export const VIDEO_EXTENSIONS = ['.mp4'];
export const AUDIO_EXTENSIONS = ['.wav', '.mp3', '.m4a', '.aac', '.flac', '.ogg', '.opus'];
/** Most copies of the music track looped to cover the video (a 4 h video over a 15 s track). */
export const MAX_MUSIC_LOOPS = 1000;
/** Shortest music track accepted (a loop with crossfades needs some material). */
export const MIN_MUSIC_SECONDS = 1;
/** Frames the narration may run past the end of the video before the job fails (M3). */
export const NARRATION_OVERRUN_FRAMES = 2;
/**
 * Default music level in the pauses, relative to the narration's integrated loudness (decision 68: about
 * −18 dB under the voice). Ducking takes `duck.reduction_db` more off while the voice speaks.
 */
export const DEFAULT_MUSIC_GAIN_DB = -18;
/** Integrated loudness / true peak tolerance of the delivered file before a warning is reported (M6). */
export const LOUDNESS_TOLERANCE_LU = 1;
const BITRATE_PATTERN = /^([1-9][0-9]{0,8}(?:\.[0-9]{1,3})?)([kKmM]?)$/;
export const CONTROL = /[\u0000-\u001F\u007F]/;

/** Audio of the delivery file (decision 75): AAC-LC, 48 kHz, stereo, 384 kbps. */
export const AUDIO_CODEC_ARGS = ['-c:a', 'aac', '-profile:a', 'aac_low', '-b:a', '384k', '-ar', '48000', '-ac', '2'];
/** Ducking keys on the narration normalised to this loudness, so the reduction does not depend on the voice level. */
export const KEY_LOUDNESS_LUFS = -20;
/** Ratio of the ducking compressor (the filter's maximum): the reduction is ≈ (level − threshold) × 0.95. */
export const DUCK_RATIO = 20;
/**
 * Head-room taken from the true-peak target for the loudnorm pass: AAC encoding adds inter-sample overshoot
 * (≈ 0.3–0.5 dB), and the measured peak of the delivered file must stay at or below `true_peak`.
 */
export const AAC_PEAK_MARGIN_DB = 0.5;

function rejectUnknown(body, allowed, label) {
  const unknown = Object.keys(body).filter((key) => !allowed.includes(key));
  if (unknown.length > 0) {
    throw invalid('unknown_field', `unknown field(s)${label ? ` in ${label}` : ''}: ${unknown.join(', ')}`);
  }
}

function number(value, field, min, max, fallback, { integer = false } = {}) {
  if (value === undefined || value === null) {
    return fallback;
  }
  if (typeof value !== 'number' || !Number.isFinite(value) || value < min || value > max || (integer && !Number.isInteger(value))) {
    throw invalid('invalid_value', `${field} must be ${integer ? 'an integer' : 'a number'} between ${min} and ${max}`);
  }

  return value;
}

function object(value, field, allowed) {
  if (value === undefined || value === null) {
    return {};
  }
  if (typeof value !== 'object' || Array.isArray(value)) {
    throw invalid('invalid_value', `${field} must be an object`);
  }
  rejectUnknown(value, allowed, field);

  return value;
}

/**
 * A media path: relative to MEDIA_ROOT (see {@link normaliseRelative}), no control characters (the scene list
 * file is line based), one of the given extensions.
 */
function mediaPath(value, field, extensions) {
  const normalised = normaliseRelative(value, field);
  if (CONTROL.test(normalised)) {
    throw invalid('invalid_path', `${field} must not contain control characters`);
  }
  const lower = normalised.toLowerCase();
  if (!extensions.some((extension) => lower.endsWith(extension))) {
    throw invalid('invalid_value', `${field} must be a ${extensions.join(', ')} file`);
  }

  return normalised;
}

/**
 * `8M` → 8000, `8000k` → 8000, `8000000` → 8000 (kbit/s, integer).
 */
export function bitrateKbps(value) {
  const match = typeof value === 'string' ? BITRATE_PATTERN.exec(value) : null;
  if (!match) {
    throw invalid('invalid_value', 'video_bitrate must look like 8M or 8000k');
  }
  const amount = Number(match[1]);
  const unit = match[2].toLowerCase();
  const kbps = Math.round(unit === 'm' ? amount * 1000 : unit === 'k' ? amount : amount / 1000);
  if (kbps < 100 || kbps > 100_000) {
    throw invalid('invalid_value', 'video_bitrate must be between 100k and 100M');
  }

  return kbps;
}

function frameCount(value, field) {
  if (!Number.isInteger(value) || value < 1 || value > MAX_SCENE_FRAMES) {
    throw invalid('invalid_value', `${field} must be an integer between 1 and ${MAX_SCENE_FRAMES}`);
  }

  return value;
}

/**
 * `scenes` entries: a path string, or `{path, frames?}`. `scene_frames` (optional) is a parallel list of frame
 * counts; a scene must not get its count from both.
 *
 * @returns {{scenes: string[], sceneFrames: (number|null)[]}}
 */
function parseScenes(scenesValue, sceneFramesValue) {
  if (!Array.isArray(scenesValue) || scenesValue.length === 0 || scenesValue.length > MAX_SCENES) {
    throw invalid('invalid_value', `scenes must be a list of 1 to ${MAX_SCENES} video paths`);
  }
  let parallel = null;
  if (sceneFramesValue !== undefined && sceneFramesValue !== null) {
    if (!Array.isArray(sceneFramesValue) || sceneFramesValue.length !== scenesValue.length) {
      throw invalid('invalid_value', 'scene_frames must be a list with one frame count per scene');
    }
    parallel = sceneFramesValue.map((frames, index) => frameCount(frames, `scene_frames[${index}]`));
  }
  const scenes = [];
  const sceneFrames = [];
  scenesValue.forEach((scene, index) => {
    const field = `scenes[${index}]`;
    let frames = parallel ? parallel[index] : null;
    if (scene !== null && typeof scene === 'object' && !Array.isArray(scene)) {
      rejectUnknown(scene, SCENE_FIELDS, field);
      scenes.push(mediaPath(scene.path, `${field}.path`, VIDEO_EXTENSIONS));
      if (scene.frames !== undefined && scene.frames !== null) {
        if (parallel) {
          throw invalid('invalid_value', `${field}.frames and scene_frames must not both be given`);
        }
        frames = frameCount(scene.frames, `${field}.frames`);
      }
    } else {
      scenes.push(mediaPath(scene, field, VIDEO_EXTENSIONS));
    }
    sceneFrames.push(frames);
  });

  return { scenes, sceneFrames };
}

/**
 * @param {Record<string, unknown>} body
 */
export function parseAssemblyRequest(body) {
  rejectUnknown(body, FIELDS);
  if (!validId(body.id)) {
    throw invalid('invalid_id', 'id must match ^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$');
  }
  const { scenes, sceneFrames } = parseScenes(body.scenes, body.scene_frames);
  const narration = mediaPath(body.narration, 'narration', AUDIO_EXTENSIONS);
  const music = body.music === undefined || body.music === null ? null : mediaPath(body.music, 'music', AUDIO_EXTENSIONS);
  const output = mediaPath(body.output, 'output', ['.mp4']);
  if (!output.startsWith(`${OUTPUT_ROOT}/`)) {
    throw invalid('invalid_path', `output must be below ${OUTPUT_ROOT}/`);
  }
  if ([...scenes, narration, music].includes(output)) {
    throw invalid('invalid_path', 'output must not be one of the inputs');
  }

  const loudness = object(body.loudness, 'loudness', LOUDNESS_FIELDS);
  const duck = object(body.duck, 'duck', DUCK_FIELDS);
  const videoBitrate = body.video_bitrate ?? '8M';
  const kbps = bitrateKbps(videoBitrate);

  return {
    kind: 'assembly',
    id: body.id,
    scenes,
    sceneFrames,
    narration,
    music,
    output,
    fps: number(body.fps, 'fps', 1, 120, 30, { integer: true }),
    videoBitrate,
    videoBitrateKbps: kbps,
    gop: number(body.gop, 'gop', 1, 600, 15, { integer: true }),
    loudness: {
      integrated: number(loudness.integrated, 'loudness.integrated', -70, -5, -14),
      truePeak: number(loudness.true_peak, 'loudness.true_peak', -9, 0, -1),
      lra: number(loudness.lra, 'loudness.lra', 1, 50, 11),
    },
    musicGainDb: number(body.music_gain_db, 'music_gain_db', -60, 12, DEFAULT_MUSIC_GAIN_DB),
    duck: {
      reductionDb: number(duck.reduction_db, 'duck.reduction_db', 0, 40, 18),
      attackMs: number(duck.attack_ms, 'duck.attack_ms', 0.01, 2000, 20),
      releaseMs: number(duck.release_ms, 'duck.release_ms', 0.01, 9000, 400),
    },
    musicCrossfadeMs: number(body.music_crossfade_ms, 'music_crossfade_ms', 0, 30_000, 2000, { integer: true }),
    musicFadeOutMs: number(body.music_fade_out_ms, 'music_fade_out_ms', 0, 60_000, 3000, { integer: true }),
  };
}

/** A number for a filter graph: fixed point, at most 6 decimals, no exponent, no trailing zeros. */
export function num(value) {
  if (!Number.isFinite(value) || Math.abs(value) >= 1e15) {
    throw new RangeError(`not a finite number below 1e15: ${value}`);
  }
  const fixed = value.toFixed(6).replace(/\.?0+$/, '');

  return fixed === '-0' ? '0' : fixed;
}

/**
 * Concat demuxer list (`ffconcat`) for absolute scene paths the service resolved itself (after following
 * symlinks). The list is line based, so every resolved path is checked again for control characters: a symlink
 * whose target name holds a newline would otherwise add a line (e.g. another `file` directive) to the list.
 * Quotes are escaped the concat way (`'` → `'\''`).
 *
 * @throws {HttpError} 422 `invalid_path` when a resolved path contains a control character
 */
export function concatList(absolutePaths) {
  const lines = absolutePaths.map((file, index) => {
    if (CONTROL.test(file)) {
      throw invalid('invalid_path', `scenes[${index}] resolves to a path with control characters`);
    }
    return `file '${file.replace(/'/g, "'\\''")}'`;
  });

  return `ffconcat version 1.0\n${lines.join('\n')}\n`;
}

const COMMON = ['-hide_banner', '-nostdin', '-y', '-nostats'];
const PROGRESS = ['-progress', 'pipe:1', '-stats_period', '1'];
/** Before every `-i`: inputs are local files only (no network, no `subfile:`/`concat:` tricks inside the list). */
export const FILE_ONLY = ['-protocol_whitelist', 'file'];
/** The concat demuxer also opens the list file: `file` covers both. */
const input = (file) => [...FILE_ONLY, '-i', file];
/** BT.709 colour tags of HD video (the scene renders carry the same, L3). */
export const BT709_ARGS = ['-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-color_range', 'tv'];

/**
 * Step 2: concatenated scenes re-encoded for delivery (decision 75): H.264 High, yuv420p, constant `fps`,
 * BT.709 tags, target bitrate with maxrate ×1.25 / bufsize ×2, closed GOP of `gop` frames with no scene-cut
 * keyframes, 2 B-frames. Video only. This is an intermediate file (muxed later), so no faststart here: the
 * final mux moves `moov` to the front.
 */
export function videoArgs(request, { list, output }) {
  const kbps = request.videoBitrateKbps;

  return [
    ...COMMON, ...PROGRESS,
    '-f', 'concat', '-safe', '0', ...input(list),
    '-map', '0:v:0', '-an', '-sn', '-dn',
    '-c:v', 'libx264', '-preset', 'medium', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
    '-r', String(request.fps), '-fps_mode', 'cfr', ...BT709_ARGS,
    '-b:v', `${kbps}k`, '-maxrate', `${Math.round(kbps * 1.25)}k`, '-bufsize', `${kbps * 2}k`,
    '-g', String(request.gop), '-keyint_min', String(request.gop), '-sc_threshold', '0', '-flags', '+cgop', '-bf', '2',
    '-f', 'mp4', output,
  ];
}

/**
 * Loudness of one audio file alone (narration: ducking key and music reference; music: its own level, M5).
 */
export function loudnessMeasureArgs(file) {
  return [...COMMON, ...input(file), '-map', '0:a:0', '-af', 'loudnorm=print_format=json', '-f', 'null', '-'];
}

/**
 * Gain (dB) that puts the music at `music_gain_db` relative to the narration (M5):
 * `narrationLufs + musicGainDb − musicLufs`. When either loudness is unknown (silence, unreadable), the gain is
 * `musicGainDb` itself.
 */
export function relativeMusicGainDb(narrationLufs, musicLufs, relativeDb) {
  if (!Number.isFinite(narrationLufs) || !Number.isFinite(musicLufs)) {
    return relativeDb;
  }

  return Math.min(60, Math.max(-90, narrationLufs + relativeDb - musicLufs));
}

/**
 * Loop plan of the music (L6): how many crossfaded copies of the track make one loop unit, built once in the
 * work dir. The mux then reads that unit with `-stream_loop -1` (one input), trims it to the video length and
 * pads it with silence if it ever ends early (L5).
 *
 * - track ≥ video: the track is used as it is (`copies` 1, no crossfade, no unit file).
 * - otherwise: `copies` crossfaded copies cover the video; the unit is those copies with one spare (so the
 *   loop point of `-stream_loop` is never reached in practice), capped at {@link MAX_MUSIC_LOOPS}.
 *
 * @returns {{copies: number, crossfadeS: number, unitCopies: number}}
 */
export function musicLoopPlan(musicS, videoS, crossfadeS) {
  if (!(musicS >= MIN_MUSIC_SECONDS)) {
    throw invalid('music_too_short', `music is too short (${num(musicS || 0)} s; at least ${MIN_MUSIC_SECONDS} s)`);
  }
  if (musicS >= videoS) {
    return { copies: 1, crossfadeS: 0, unitCopies: 1 };
  }
  const crossfade = Math.min(crossfadeS, musicS / 2);
  let copies = Math.max(2, Math.ceil((videoS - crossfade) / (musicS - crossfade)));
  while (copies * musicS - (copies - 1) * crossfade < videoS) {
    copies += 1;
  }
  if (copies > MAX_MUSIC_LOOPS) {
    throw invalid('music_too_short', `music is too short for this video: ${copies} loops needed (at most ${MAX_MUSIC_LOOPS})`);
  }

  return { copies, crossfadeS: crossfade, unitCopies: Math.min(MAX_MUSIC_LOOPS, copies + 1) };
}

const STEREO_48K = 'aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo';

/**
 * Step 3b: one loop unit of the music (`unitCopies` copies joined with `acrossfade`), written once as FLAC in
 * the work dir. The track is opened once and split inside the graph (no input per copy). Copies after the first
 * start with the crossfade, so the loop unit itself loops cleanly only at its own seams; the last seam (unit →
 * unit with `-stream_loop`) is a cut, which the spare copy keeps out of the video in practice.
 */
export function musicUnitArgs(music, plan, output) {
  const n = plan.unitCopies;
  const parts = [`[0:a]${STEREO_48K}${n > 1 ? `,asplit=${n}${Array.from({ length: n }, (_, index) => `[m${index}]`).join('')}` : '[m0]'}`];
  let current = '[m0]';
  for (let index = 1; index < n; index += 1) {
    const label = index === n - 1 ? '[unit]' : `[x${index}]`;
    parts.push(plan.crossfadeS > 0
      ? `${current}[m${index}]acrossfade=d=${num(plan.crossfadeS)}:c1=qsin:c2=qsin${label}`
      : `${current}[m${index}]concat=n=2:v=0:a=1${label}`);
    current = label;
  }
  if (n === 1) {
    parts.push('[m0]anull[unit]');
  }

  return [
    ...COMMON, ...PROGRESS,
    ...input(music),
    '-filter_complex', parts.join(';'),
    '-map', '[unit]', '-c:a', 'flac', '-f', 'flac', output,
  ];
}

/**
 * Loudness filter: measuring (`print_format=json`) or applying the measured values with `linear=true` (decision
 * 68). Non-finite measurements (silence) fall back to the one-pass dynamic mode.
 */
export function loudnormFilter(loudness, measured = null) {
  const target = `I=${num(loudness.integrated)}:TP=${num(Math.max(-9, loudness.truePeak - AAC_PEAK_MARGIN_DB))}:LRA=${num(loudness.lra)}`;
  if (!measured) {
    return `loudnorm=${target}:print_format=json`;
  }
  const values = ['input_i', 'input_tp', 'input_lra', 'input_thresh', 'target_offset'].map((key) => Number(measured[key]));
  if (!values.every(Number.isFinite)) {
    return `loudnorm=${target}:print_format=json`;
  }
  const [i, tp, lra, thresh, offset] = values.map(num);

  return `loudnorm=${target}:measured_I=${i}:measured_TP=${tp}:measured_LRA=${lra}:measured_thresh=${thresh}:offset=${offset}:linear=true:print_format=json`;
}

/**
 * Audio graph (steps 4–5): narration resampled to 48 kHz stereo, padded/trimmed to the video length; the music
 * (optional, one input: the track or its loop unit read with `-stream_loop -1`) padded with silence, trimmed,
 * faded out, at the gain relative to the narration (M5), ducked with `sidechaincompress` keyed by the
 * narration; mixed; then loudnorm and back to 48 kHz stereo. Output label `[aout]`.
 *
 * @param {ReturnType<typeof parseAssemblyRequest>} request
 * @param {{videoS: number, narrationInput: number, musicInput: number|null, musicGainDb: number, narrationLufs: number|null, measured: object|null}} plan
 */
export function audioGraph(request, plan) {
  const v = num(plan.videoS);
  const parts = [];
  const hasMusic = plan.musicInput !== null && plan.musicInput !== undefined;
  parts.push(`[${plan.narrationInput}:a]${STEREO_48K},apad=whole_dur=${v},atrim=duration=${v},asetpts=PTS-STARTPTS${hasMusic ? ',asplit=2[narr][key]' : '[narr]'}`);

  let mixed = '[narr]';
  if (hasMusic) {
    const fadeS = Math.min(request.musicFadeOutMs / 1000, plan.videoS);
    const fade = fadeS > 0 ? `,afade=t=out:st=${num(Math.max(0, plan.videoS - fadeS))}:d=${num(fadeS)}` : '';
    parts.push(`[${plan.musicInput}:a]${STEREO_48K},apad=whole_dur=${v},atrim=duration=${v},asetpts=PTS-STARTPTS${fade},volume=${num(plan.musicGainDb)}dB[music]`);

    let musicOut = '[music]';
    if (request.duck.reductionDb > 0) {
      // Key normalised to KEY_LOUDNESS_LUFS (level_sc), threshold set so speech at that level is reduced by ≈ reduction_db.
      const keyGainDb = Number.isFinite(plan.narrationLufs) ? KEY_LOUDNESS_LUFS - plan.narrationLufs : 0;
      const levelSc = Math.min(64, Math.max(0.015625, 10 ** (keyGainDb / 20)));
      const thresholdDb = KEY_LOUDNESS_LUFS - request.duck.reductionDb / (1 - 1 / DUCK_RATIO);
      const threshold = Math.min(1, Math.max(0.000976563, 10 ** (thresholdDb / 20)));
      parts.push(`[music][key]sidechaincompress=threshold=${num(threshold)}:ratio=${DUCK_RATIO}:attack=${num(request.duck.attackMs)}`
        + `:release=${num(request.duck.releaseMs)}:makeup=1:level_sc=${num(levelSc)}:detection=rms[ducked]`);
      musicOut = '[ducked]';
    } else {
      parts.push('[key]anullsink');
    }
    parts.push(`[narr]${musicOut}amix=inputs=2:duration=first:dropout_transition=0:normalize=0[mix]`);
    mixed = '[mix]';
  }
  parts.push(`${mixed}${loudnormFilter(request.loudness, plan.measured)},${STEREO_48K}[aout]`);

  return parts.join(';');
}

/** Music input: the track, or the loop unit read with `-stream_loop -1` (one input either way). */
function musicInputArgs(music, looped) {
  return looped ? ['-stream_loop', '-1', ...input(music)] : input(music);
}

/**
 * Step 4: measures the loudness of the final mix (loudnorm first pass).
 *
 * @param {{narration: string, music: string|null, musicLooped: boolean, videoS: number, musicGainDb: number, narrationLufs: number|null}} mix
 */
export function mixMeasureArgs(request, mix) {
  return [
    ...COMMON, ...PROGRESS,
    ...input(mix.narration),
    ...(mix.music ? musicInputArgs(mix.music, mix.musicLooped) : []),
    '-filter_complex', audioGraph(request, { ...mix, narrationInput: 0, musicInput: mix.music ? 1 : null, measured: null }),
    '-map', '[aout]', '-f', 'null', '-',
  ];
}

/**
 * Step 5: applies the measured loudness, encodes AAC-LC 48 kHz stereo 384 kbps and muxes it with the video
 * (copied), cut to the video length, faststart (`moov` before `mdat`).
 */
export function muxArgs(request, mix) {
  return [
    ...COMMON, ...PROGRESS,
    ...input(mix.video),
    ...input(mix.narration),
    ...(mix.music ? musicInputArgs(mix.music, mix.musicLooped) : []),
    '-filter_complex', audioGraph(request, { ...mix, narrationInput: 1, musicInput: mix.music ? 2 : null }),
    '-map', '0:v:0', '-map', '[aout]',
    '-c:v', 'copy', ...AUDIO_CODEC_ARGS,
    '-t', num(mix.videoS), '-movflags', '+faststart',
    '-f', 'mp4', mix.output,
  ];
}

/**
 * Loudness of the delivered file: EBU R128 with true peak (summary only).
 */
export function outputMeasureArgs(file) {
  return [...COMMON, ...PROGRESS, ...input(file), '-map', '0:a:0', '-af', 'ebur128=peak=true:framelog=quiet', '-f', 'null', '-'];
}

/** ffprobe of one video: container format, first video stream (with its frame count) and duration, as JSON. */
export function probeVideoArgs(file) {
  return [
    ...FILE_ONLY, '-v', 'error', '-select_streams', 'v:0',
    '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,pix_fmt,nb_frames:format=format_name,duration',
    '-of', 'json', file,
  ];
}

/** ffprobe of an audio file: container duration and whether it has an audio stream. */
export function probeAudioArgs(file) {
  return [...FILE_ONLY, '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', file];
}

/** Key-frame flags of the first packets of the video stream (to report the GOP). */
export function probeGopArgs(file, packets) {
  return [...FILE_ONLY, '-v', 'error', '-select_streams', 'v:0', '-read_intervals', `%+#${packets}`, '-show_entries', 'packet=flags', '-of', 'csv=p=0', file];
}

/**
 * `30/1` → 30, `30000/1001` → 29.97 (3 decimals); null when unreadable.
 */
export function parseRate(value) {
  const match = typeof value === 'string' ? /^(\d+)(?:\/(\d+))?$/.exec(value.trim()) : null;
  if (!match) {
    return null;
  }
  const denominator = match[2] === undefined ? 1 : Number(match[2]);
  if (denominator === 0) {
    return null;
  }

  return Number((Number(match[1]) / denominator).toFixed(3));
}

/**
 * Parsed ffprobe JSON of a video ({@link probeVideoArgs}), or null when it has no video stream.
 * `frames` is the stream's `nb_frames` (from the MP4 sample table; null when the container does not say).
 *
 * @returns {{formatName: string|null, codec: string|null, profile: string|null, width: number, height: number, rate: string, fps: number|null, pixFmt: string|null, frames: number|null, durationS: number|null}|null}
 */
export function parseVideoProbe(stdout) {
  let data;
  try {
    data = JSON.parse(stdout);
  } catch {
    return null;
  }
  const stream = data?.streams?.[0];
  if (!stream || !Number.isInteger(stream.width) || !Number.isInteger(stream.height)) {
    return null;
  }
  const duration = Number.parseFloat(data?.format?.duration);
  const frames = Number(stream.nb_frames);

  return {
    formatName: typeof data?.format?.format_name === 'string' ? data.format.format_name : null,
    codec: stream.codec_name ?? null,
    profile: stream.profile ?? null,
    width: stream.width,
    height: stream.height,
    rate: String(stream.r_frame_rate ?? ''),
    fps: parseRate(stream.r_frame_rate),
    pixFmt: stream.pix_fmt ?? null,
    frames: Number.isInteger(frames) && frames >= 0 ? frames : null,
    durationS: Number.isFinite(duration) ? duration : null,
  };
}

/** Whether an ffprobe `format_name` (e.g. `mov,mp4,m4a,3gp,3g2,mj2`) is the MP4 family (M1). */
export function isMp4Format(formatName) {
  return typeof formatName === 'string' && formatName.split(',').includes('mp4');
}

/**
 * Parsed ffprobe JSON of an audio file: duration, or null when there is no audio stream.
 */
export function parseAudioProbe(stdout) {
  let data;
  try {
    data = JSON.parse(stdout);
  } catch {
    return null;
  }
  if (!data?.streams?.[0]) {
    return null;
  }
  const duration = Number.parseFloat(data?.format?.duration);

  return { durationS: Number.isFinite(duration) ? duration : null };
}

/**
 * Distance in frames between the first two key frames (`K` flag), or null with fewer than two.
 */
export function parseGop(stdout) {
  const keys = [];
  stdout.split('\n').map((line) => line.trim()).filter(Boolean).forEach((flags, index) => {
    if (flags.startsWith('K')) {
      keys.push(index);
    }
  });

  return keys.length >= 2 ? keys[1] - keys[0] : null;
}

/**
 * Seconds of output written so far, from a line of `-progress` output (`out_time_us=…`; `out_time_ms` is also
 * in microseconds, FFmpeg's historical naming). Null for other lines or `N/A`.
 */
export function progressSeconds(line) {
  const match = /^out_time_(?:us|ms)=(-?\d+)$/.exec(line.trim());
  if (!match) {
    return null;
  }
  const seconds = Number(match[1]) / 1e6;

  return seconds >= 0 ? seconds : null;
}

/** Whether a line belongs to the `-progress` key=value stream (kept out of the log tail). */
export function isProgressLine(line) {
  return /^[a-z_0-9]+=\S*$/.test(line.trim());
}

/** One `"key" : "value"` line of the loudnorm JSON block. */
const LOUDNORM_ENTRY = /^\s*"([a-z_]+)"\s*:\s*"([^"]*)"\s*,?\s*$/;

/**
 * The JSON block loudnorm prints after `[Parsed_loudnorm_N @ …]` (the last one when there are several). Lines
 * of other output mixed into the block (`-progress` lines, other filters' logs) are skipped: only
 * `"key" : "value"` lines between `{` and `}` are read.
 *
 * @param {string[]} lines
 * @returns {Record<string, string>|null}
 */
export function parseLoudnormJson(lines) {
  let start = -1;
  lines.forEach((line, index) => {
    if (/\[Parsed_loudnorm_\d+ @/.test(line)) {
      start = index;
    }
  });
  if (start === -1) {
    return null;
  }
  const open = lines.findIndex((line, index) => index > start && line.trim() === '{');
  const close = open === -1 ? -1 : lines.findIndex((line, index) => index > open && line.trim() === '}');
  if (open === -1 || close === -1) {
    return null;
  }
  const entries = lines.slice(open + 1, close).map((line) => LOUDNORM_ENTRY.exec(line)).filter(Boolean);
  if (entries.length === 0) {
    return null;
  }

  return Object.fromEntries(entries.map((match) => [match[1], match[2]]));
}

/**
 * Which way loudnorm applied the second pass (`linear` or `dynamic`), from its JSON block; null when absent.
 * loudnorm falls back to `dynamic` when the linear gain would push the true peak over the target.
 */
export function normalizationType(measured) {
  const value = typeof measured?.normalization_type === 'string' ? measured.normalization_type.trim().toLowerCase() : '';

  return ['linear', 'dynamic'].includes(value) ? value : null;
}

/**
 * Warnings about the delivered loudness (M6): integrated loudness more than {@link LOUDNESS_TOLERANCE_LU} away
 * from the target, true peak above the ceiling, or loudness unmeasurable (silence). The job is still `done`; the
 * warnings go to the status for T14c. The normalization type is reported next to the loudness, not warned
 * about: loudnorm switches to `dynamic` whenever the linear gain would break the true-peak ceiling, which is
 * common with speech (measured: the peaky test narration).
 *
 * @param {{integrated: number|null, true_peak: number|null}} measured on the delivered file
 * @param {{integrated: number, truePeak: number}} target
 * @returns {{code: string, message: string}[]}
 */
export function loudnessWarnings(measured, target) {
  const warnings = [];
  if (measured.integrated === null) {
    warnings.push({ code: 'loudness_unmeasured', message: 'the integrated loudness of the output could not be measured' });
  } else if (Math.abs(measured.integrated - target.integrated) > LOUDNESS_TOLERANCE_LU) {
    warnings.push({
      code: 'loudness_off_target',
      message: `integrated loudness ${num(measured.integrated)} LUFS is more than ${LOUDNESS_TOLERANCE_LU} LU from the target ${num(target.integrated)} LUFS`,
    });
  }
  if (measured.true_peak !== null && measured.true_peak > target.truePeak) {
    warnings.push({ code: 'true_peak_over', message: `true peak ${num(measured.true_peak)} dBTP is above ${num(target.truePeak)} dBTP` });
  }

  return warnings;
}

function summaryValue(lines, label) {
  for (const line of lines) {
    const match = new RegExp(`^\\s*${label}:\\s*(-?(?:\\d+(?:\\.\\d+)?|inf))\\s`).exec(`${line} `);
    if (match) {
      const value = Number(match[1].replace('inf', 'Infinity'));
      return Number.isFinite(value) ? value : null;
    }
  }

  return null;
}

/**
 * Integrated loudness (LUFS), true peak (dBTP) and loudness range (LU) from the `ebur128` summary
 * (`I: -14.0 LUFS`, `LRA: 5.3 LU`, `Peak: -1.2 dBFS`) — the last summary when there are several. `-progress`
 * lines mixed into the output are ignored. Null fields when absent or not finite (`-inf` for silence).
 *
 * @param {string[]} lines
 */
export function parseEbur128Summary(lines) {
  const start = lines.findLastIndex((line) => /\[Parsed_ebur128_\d+ @ [^\]]+\] Summary:/.test(line));
  const summary = start === -1 ? [] : lines.slice(start + 1).filter((line) => !isProgressLine(line));

  return {
    integrated: summaryValue(summary, 'I'),
    true_peak: summaryValue(summary, 'Peak'),
    lra: summaryValue(summary, 'LRA'),
  };
}
