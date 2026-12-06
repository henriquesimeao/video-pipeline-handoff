import { HttpError, invalid } from './errors.mjs';
import { FILE_ONLY, parseRate } from './assembly.mjs';
import { normaliseRelative } from './paths.mjs';
import { runProcess } from './process.mjs';

/**
 * Media probing for `POST /probe` (T18b §1; T18a stages a clip and asks for its facts) and for the character clip
 * fitting (lib/clip.mjs), which must see the same numbers. ffprobe only, argument arrays, the file opened with
 * `-protocol_whitelist file`.
 */

/** Hard limit of one probe, the frame count included (`POST /probe` answers within it). */
export const PROBE_TIMEOUT_MS = 20_000;
/** Most frames a counted probe reports (a guard against nonsense values). */
const MAX_FRAMES = 100_000_000;

/**
 * `POST /probe` body: `{path}` only (relative to MEDIA_ROOT; checked again against the disk by the handler).
 *
 * @param {Record<string, unknown>} body
 * @returns {{path: string}}
 */
export function parseProbeRequest(body) {
  const unknown = Object.keys(body).filter((key) => key !== 'path');
  if (unknown.length > 0) {
    throw invalid('unknown_field', `unknown field(s): ${unknown.join(', ')}`);
  }

  return { path: normaliseRelative(body.path, 'path') };
}

/** Streams (video and audio, attached pictures marked) and the container duration, as JSON. */
export function mediaProbeArgs(file) {
  return [
    ...FILE_ONLY, '-v', 'error',
    '-show_entries', 'stream=index,codec_type,codec_name,width,height,avg_frame_rate,r_frame_rate,pix_fmt,nb_frames,duration:stream_disposition=attached_pic:format=duration',
    '-of', 'json', file,
  ];
}

/** Decodes the first video stream and counts its frames (`nb_read_frames`), for containers without `nb_frames`. */
export function countFramesArgs(file) {
  return [...FILE_ONLY, '-v', 'error', '-select_streams', 'v:0', '-count_frames', '-show_entries', 'stream=nb_read_frames', '-of', 'json', file];
}

/** `25/1` → {num: 25, den: 1}; null for `0/0`, zero or unreadable values. */
export function rational(value) {
  const match = typeof value === 'string' ? /^(\d+)(?:\/(\d+))?$/.exec(value.trim()) : null;
  if (!match) {
    return null;
  }
  const num = Number(match[1]);
  const den = match[2] === undefined ? 1 : Number(match[2]);

  return num > 0 && den > 0 ? { num, den } : null;
}

const positiveSeconds = (value) => {
  const seconds = Number.parseFloat(value);
  return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
};

/**
 * Parsed {@link mediaProbeArgs} answer, or null when there is no video stream (attached pictures, such as an MP3
 * cover, are not video). The frame rate is the stream's average rate (`avg_frame_rate`), else `r_frame_rate`;
 * `fps` has at most 3 decimals (as `/assemblies` reports it), `fpsExact` is the full ratio. `frames` is the
 * container's `nb_frames`, null when the container does not say (WebM, some MOVs): count them then.
 *
 * @returns {{codec: string|null, width: number, height: number, pixFmt: string|null, fps: number, fpsExact: number, frames: number|null, durationS: number|null, hasAudio: boolean}|null}
 */
export function parseMediaProbe(stdout) {
  let data;
  try {
    data = JSON.parse(stdout);
  } catch {
    return null;
  }
  const streams = Array.isArray(data?.streams) ? data.streams : [];
  const video = streams.find((stream) => stream.codec_type === 'video' && Number(stream.disposition?.attached_pic ?? 0) !== 1);
  if (!video || !Number.isInteger(video.width) || !Number.isInteger(video.height) || video.width < 1 || video.height < 1) {
    return null;
  }
  const rate = rational(video.avg_frame_rate) ?? rational(video.r_frame_rate);
  if (!rate) {
    return null;
  }
  const frames = Number(video.nb_frames);

  return {
    codec: typeof video.codec_name === 'string' ? video.codec_name : null,
    width: video.width,
    height: video.height,
    pixFmt: typeof video.pix_fmt === 'string' ? video.pix_fmt : null,
    fps: parseRate(`${rate.num}/${rate.den}`),
    fpsExact: rate.num / rate.den,
    frames: Number.isInteger(frames) && frames >= 1 && frames <= MAX_FRAMES ? frames : null,
    durationS: positiveSeconds(video.duration) ?? positiveSeconds(data?.format?.duration),
    hasAudio: streams.some((stream) => stream.codec_type === 'audio'),
  };
}

/** `nb_read_frames` of a {@link countFramesArgs} answer, or null. */
export function parseCountedFrames(stdout) {
  try {
    const frames = Number(JSON.parse(stdout)?.streams?.[0]?.nb_read_frames);
    return Number.isInteger(frames) && frames >= 1 && frames <= MAX_FRAMES ? frames : null;
  } catch {
    return null;
  }
}

/**
 * The answer of `POST /probe`: `{duration_ms, frames, fps, width, height, codec, pix_fmt, has_audio}`.
 * `duration_ms` is the stream (else container) duration, else `frames / fps`.
 */
export function publicProbe(probe) {
  const seconds = probe.durationS ?? probe.frames / probe.fpsExact;

  return {
    duration_ms: Math.round(seconds * 1000),
    frames: probe.frames,
    fps: probe.fps,
    width: probe.width,
    height: probe.height,
    codec: probe.codec,
    pix_fmt: probe.pixFmt,
    has_audio: probe.hasAudio,
  };
}

function timedOut(label, timeoutMs) {
  return new HttpError(504, 'probe_timeout', `${label}: ffprobe did not finish within ${Math.round(timeoutMs / 1000)} s`);
}

/**
 * Runs ffprobe on one file (already resolved inside MEDIA_ROOT by the caller). One call reads the streams; when
 * the container has no frame count, a second call decodes the video and counts the frames, within what is left of
 * the same time limit.
 *
 * Errors: 422 `invalid_media` (no video stream, unreadable file, no decodable frame), 504 `probe_timeout`.
 */
export class MediaProber {
  /**
   * @param {{ffprobe: string[], timeoutMs?: number}} options
   */
  constructor({ ffprobe, timeoutMs = PROBE_TIMEOUT_MS }) {
    this.ffprobe = ffprobe;
    this.timeoutMs = timeoutMs;
  }

  /**
   * @param {string} file absolute path
   * @param {{signal?: AbortSignal, label?: string}} [options] `label` names the file in error messages
   * @returns {Promise<NonNullable<ReturnType<typeof parseMediaProbe>> & {frames: number}>}
   */
  async probe(file, { signal, label = 'path' } = {}) {
    const deadline = Date.now() + this.timeoutMs;
    const first = await runProcess(this.ffprobe, mediaProbeArgs(file), { timeoutMs: this.timeoutMs, signal });
    if (first.timedOut) {
      throw timedOut(label, this.timeoutMs);
    }
    if (first.aborted) {
      throw new HttpError(499, 'cancelled', `${label}: probe cancelled`);
    }
    const parsed = first.code === 0 ? parseMediaProbe(first.stdout) : null;
    if (!parsed) {
      throw invalid('invalid_media', `${label} is not a readable video (ffprobe found no video stream)`);
    }
    if (parsed.frames !== null) {
      return parsed;
    }
    const remaining = deadline - Date.now();
    if (remaining <= 0) {
      throw timedOut(label, this.timeoutMs);
    }
    const counted = await runProcess(this.ffprobe, countFramesArgs(file), { timeoutMs: remaining, signal });
    if (counted.timedOut) {
      throw timedOut(`${label} (counting frames)`, this.timeoutMs);
    }
    if (counted.aborted) {
      throw new HttpError(499, 'cancelled', `${label}: probe cancelled`);
    }
    const frames = counted.code === 0 ? parseCountedFrames(counted.stdout) : null;
    if (frames === null) {
      throw invalid('invalid_media', `${label} has no decodable video frame`);
    }

    return { ...parsed, frames };
  }
}
