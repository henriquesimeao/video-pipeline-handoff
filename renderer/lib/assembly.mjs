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
  'id', 'scenes', 'narration', 'music', 'output', 'fps', 'video_bitrate', 'gop', 'loudness', 'music_gain_db',
  'duck', 'music_crossfade_ms', 'music_fade_out_ms',
];
const LOUDNESS_FIELDS = ['integrated', 'true_peak', 'lra'];
const DUCK_FIELDS = ['reduction_db', 'attack_ms', 'release_ms'];
export const MAX_SCENES = 2000;
export const VIDEO_EXTENSIONS = ['.mp4'];
export const AUDIO_EXTENSIONS = ['.wav', '.mp3', '.m4a', '.aac', '.flac', '.ogg', '.opus'];
/** Most copies of the music track looped to cover the video (a 4 h video over a 15 s track). */
export const MAX_MUSIC_LOOPS = 1000;
/** Shortest music track accepted (a loop with crossfades needs some material). */
export const MIN_MUSIC_SECONDS = 1;
const BITRATE_PATTERN = /^([1-9][0-9]{0,8}(?:\.[0-9]{1,3})?)([kKmM]?)$/;
const CONTROL = /[\u0000-\u001F\u007F]/;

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

/**
 * @param {Record<string, unknown>} body
 */
export function parseAssemblyRequest(body) {
  rejectUnknown(body, FIELDS);
  if (!validId(body.id)) {
    throw invalid('invalid_id', 'id must match ^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$');
  }
  if (!Array.isArray(body.scenes) || body.scenes.length === 0 || body.scenes.length > MAX_SCENES) {
    throw invalid('invalid_value', `scenes must be a list of 1 to ${MAX_SCENES} video paths`);
  }
  const scenes = body.scenes.map((scene, index) => mediaPath(scene, `scenes[${index}]`, VIDEO_EXTENSIONS));
  const narration = mediaPath(body.narration, 'narration', AUDIO_EXTENSIONS);
  const music = body.music === undefined || body.music === null ? null : mediaPath(body.music, 'music', AUDIO_EXTENSIONS);
  const output = mediaPath(body.output, 'output', ['.mp4']);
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
    musicGainDb: number(body.music_gain_db, 'music_gain_db', -60, 12, -6),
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
 * Concat demuxer list (`ffconcat`) for absolute scene paths the service resolved itself. Paths have no control
 * characters (checked at parse); quotes are escaped the concat way (`'` → `'\''`).
 */
export function concatList(absolutePaths) {
  const lines = absolutePaths.map((file) => `file '${file.replace(/'/g, "'\\''")}'`);

  return `ffconcat version 1.0\n${lines.join('\n')}\n`;
}

const COMMON = ['-hide_banner', '-nostdin', '-y', '-nostats'];
const PROGRESS = ['-progress', 'pipe:1', '-stats_period', '1'];

/**
 * Step 2: concatenated scenes re-encoded for delivery (decision 75): H.264 High, yuv420p, constant `fps`,
 * target bitrate with maxrate ×1.25 / bufsize ×2, closed GOP of `gop` frames with no scene-cut keyframes,
 * 2 B-frames, faststart. Video only.
 */
export function videoArgs(request, { list, output }) {
  const kbps = request.videoBitrateKbps;

  return [
    ...COMMON, ...PROGRESS,
    '-f', 'concat', '-safe', '0', '-i', list,
    '-map', '0:v:0', '-an', '-sn', '-dn',
    '-c:v', 'libx264', '-preset', 'medium', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
    '-r', String(request.fps), '-fps_mode', 'cfr',
    '-b:v', `${kbps}k`, '-maxrate', `${Math.round(kbps * 1.25)}k`, '-bufsize', `${kbps * 2}k`,
    '-g', String(request.gop), '-keyint_min', String(request.gop), '-sc_threshold', '0', '-flags', '+cgop', '-bf', '2',
    '-movflags', '+faststart',
    '-f', 'mp4', output,
  ];
}

/**
 * Loudness of the narration alone (for the ducking key level).
 */
export function narrationMeasureArgs(narration) {
  return [...COMMON, '-i', narration, '-map', '0:a:0', '-af', 'loudnorm=print_format=json', '-f', 'null', '-'];
}

/**
 * Number of music copies needed to cover `videoS` with `crossfadeS` overlaps, and the crossfade actually used
 * (at most half the track, so each overlap fits).
 *
 * @returns {{copies: number, crossfadeS: number}}
 */
export function musicLoopPlan(musicS, videoS, crossfadeS) {
  if (!(musicS >= MIN_MUSIC_SECONDS)) {
    throw new Error(`music is too short (${num(musicS || 0)} s; at least ${MIN_MUSIC_SECONDS} s)`);
  }
  if (musicS >= videoS) {
    return { copies: 1, crossfadeS: 0 };
  }
  const crossfade = Math.min(crossfadeS, musicS / 2);
  let copies = Math.max(2, Math.ceil((videoS - crossfade) / (musicS - crossfade)));
  while (copies * musicS - (copies - 1) * crossfade < videoS) {
    copies += 1;
  }
  if (copies > MAX_MUSIC_LOOPS) {
    throw new Error(`music is too short for this video: ${copies} loops needed (at most ${MAX_MUSIC_LOOPS})`);
  }

  return { copies, crossfadeS: crossfade };
}

const STEREO_48K = 'aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo';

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
    return `loudnorm=${target}:print_format=summary`;
  }
  const [i, tp, lra, thresh, offset] = values.map(num);

  return `loudnorm=${target}:measured_I=${i}:measured_TP=${tp}:measured_LRA=${lra}:measured_thresh=${thresh}:offset=${offset}:linear=true:print_format=summary`;
}

/**
 * Audio graph (steps 3–4): narration resampled to 48 kHz stereo, padded/trimmed to the video length; the music
 * (optional) looped with crossfades, trimmed, faded out, at `music_gain_db`, ducked with `sidechaincompress`
 * keyed by the narration; mixed; then loudnorm and back to 48 kHz stereo. Output label `[aout]`.
 *
 * @param {ReturnType<typeof parseAssemblyRequest>} request
 * @param {{videoS: number, narrationInput: number, musicInputs: number[], crossfadeS: number, narrationLufs: number|null, measured: object|null}} plan
 */
export function audioGraph(request, plan) {
  const v = num(plan.videoS);
  const parts = [];
  const hasMusic = plan.musicInputs.length > 0;
  parts.push(`[${plan.narrationInput}:a]${STEREO_48K},apad=whole_dur=${v},atrim=duration=${v},asetpts=PTS-STARTPTS${hasMusic ? ',asplit=2[narr][key]' : '[narr]'}`);

  let mixed = '[narr]';
  if (hasMusic) {
    plan.musicInputs.forEach((input, index) => parts.push(`[${input}:a]${STEREO_48K}[m${index}]`));
    let current = '[m0]';
    if (plan.musicInputs.length > 1) {
      if (plan.crossfadeS > 0) {
        for (let index = 1; index < plan.musicInputs.length; index += 1) {
          const label = `[x${index}]`;
          parts.push(`${current}[m${index}]acrossfade=d=${num(plan.crossfadeS)}:c1=qsin:c2=qsin${label}`);
          current = label;
        }
      } else {
        parts.push(`${plan.musicInputs.map((_, index) => `[m${index}]`).join('')}concat=n=${plan.musicInputs.length}:v=0:a=1[x]`);
        current = '[x]';
      }
    }
    const fadeS = Math.min(request.musicFadeOutMs / 1000, plan.videoS);
    const fade = fadeS > 0 ? `,afade=t=out:st=${num(Math.max(0, plan.videoS - fadeS))}:d=${num(fadeS)}` : '';
    parts.push(`${current}atrim=duration=${v},asetpts=PTS-STARTPTS${fade},volume=${num(request.musicGainDb)}dB[music]`);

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

function audioInputs(narration, music, copies) {
  const args = ['-i', narration];
  for (let index = 0; index < copies; index += 1) {
    args.push('-i', music);
  }

  return args;
}

/**
 * Step 4a: measures the loudness of the final mix (loudnorm first pass).
 */
export function mixMeasureArgs(request, { narration, music, videoS, copies, crossfadeS, narrationLufs }) {
  const musicInputs = music ? Array.from({ length: copies }, (_, index) => index + 1) : [];

  return [
    ...COMMON, ...PROGRESS,
    ...audioInputs(narration, music, music ? copies : 0),
    '-filter_complex', audioGraph(request, { videoS, narrationInput: 0, musicInputs, crossfadeS, narrationLufs, measured: null }),
    '-map', '[aout]', '-f', 'null', '-',
  ];
}

/**
 * Steps 4b–5: applies the measured loudness, encodes AAC-LC 48 kHz stereo 384 kbps and muxes it with the video
 * (copied), cut to the video length, faststart.
 */
export function muxArgs(request, { video, narration, music, videoS, copies, crossfadeS, narrationLufs, measured, output }) {
  const musicInputs = music ? Array.from({ length: copies }, (_, index) => index + 2) : [];

  return [
    ...COMMON, ...PROGRESS,
    '-i', video,
    ...audioInputs(narration, music, music ? copies : 0),
    '-filter_complex', audioGraph(request, { videoS, narrationInput: 1, musicInputs, crossfadeS, narrationLufs, measured }),
    '-map', '0:v:0', '-map', '[aout]',
    '-c:v', 'copy', ...AUDIO_CODEC_ARGS,
    '-t', num(videoS), '-movflags', '+faststart',
    '-f', 'mp4', output,
  ];
}

/**
 * Loudness of the delivered file: EBU R128 with true peak (summary only).
 */
export function outputMeasureArgs(file) {
  return [...COMMON, ...PROGRESS, '-i', file, '-map', '0:a:0', '-af', 'ebur128=peak=true:framelog=quiet', '-f', 'null', '-'];
}

/** ffprobe of one video: first video stream and the container duration, as JSON. */
export function probeVideoArgs(file) {
  return ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,pix_fmt:format=duration', '-of', 'json', file];
}

/** ffprobe of an audio file: container duration and whether it has an audio stream. */
export function probeAudioArgs(file) {
  return ['-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', file];
}

/** Key-frame flags of the first packets of the video stream (to report the GOP). */
export function probeGopArgs(file, packets) {
  return ['-v', 'error', '-select_streams', 'v:0', '-read_intervals', `%+#${packets}`, '-show_entries', 'packet=flags', '-of', 'csv=p=0', file];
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
 *
 * @returns {{codec: string|null, profile: string|null, width: number, height: number, rate: string, fps: number|null, pixFmt: string|null, durationS: number|null}|null}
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

  return {
    codec: stream.codec_name ?? null,
    profile: stream.profile ?? null,
    width: stream.width,
    height: stream.height,
    rate: String(stream.r_frame_rate ?? ''),
    fps: parseRate(stream.r_frame_rate),
    pixFmt: stream.pix_fmt ?? null,
    durationS: Number.isFinite(duration) ? duration : null,
  };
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

/**
 * The JSON block loudnorm prints after `[Parsed_loudnorm_N @ …]` (the last one when there are several).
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
  const close = lines.findIndex((line, index) => index > open && line.trim() === '}');
  if (open === -1 || close === -1) {
    return null;
  }
  try {
    return JSON.parse(lines.slice(open, close + 1).join('\n'));
  } catch {
    return null;
  }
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
 * (`I: -14.0 LUFS`, `LRA: 5.3 LU`, `Peak: -1.2 dBFS`). Null fields when absent.
 *
 * @param {string[]} lines
 */
export function parseEbur128Summary(lines) {
  const start = lines.findIndex((line) => /\[Parsed_ebur128_\d+ @ [^\]]+\] Summary:/.test(line));
  const summary = start === -1 ? [] : lines.slice(start + 1);

  return {
    integrated: summaryValue(summary, 'I'),
    true_peak: summaryValue(summary, 'Peak'),
    lra: summaryValue(summary, 'LRA'),
  };
}
