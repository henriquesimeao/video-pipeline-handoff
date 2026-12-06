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
 * Containers a clip may come in: MP4/MOV (what Flow and Omni give) and Matroska/WebM. Every ffprobe/FFmpeg run on
 * a clip opens it with `-format_whitelist`, so a playlist (`#EXTM3U`), a concat script or any other demuxer that
 * references more files is never read, whatever the file is called (T18g M1). `-protocol_whitelist file` (FILE_ONLY)
 * stays as the second layer.
 */
export const CLIP_FORMATS = ['mov', 'mp4', 'm4a', '3gp', '3g2', 'mj2', 'matroska', 'webm'];
/** Input options (before `-i` / the file) that restrict the demuxer to {@link CLIP_FORMATS}. */
export const FORMAT_ONLY = ['-format_whitelist', CLIP_FORMATS.join(',')];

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

/** Streams (video and audio, attached pictures marked), the container duration and its format name, as JSON. */
export function mediaProbeArgs(file) {
  return [
    ...FILE_ONLY, ...FORMAT_ONLY, '-v', 'error',
    '-show_entries', 'stream=index,codec_type,codec_name,width,height,avg_frame_rate,r_frame_rate,pix_fmt,nb_frames,duration:stream_disposition=attached_pic:format=duration,format_name',
    '-of', 'json', file,
  ];
}

/**
 * Counts the packets of one video stream (`nb_read_packets`) without decoding: for the video codecs of a clip one
 * packet is one frame, and it is much faster than decoding (T18g L2). `stream` is the probed stream index.
 */
export function countPacketsArgs(file, stream) {
  assertStreamIndex(stream);

  return [...FILE_ONLY, ...FORMAT_ONLY, '-v', 'error', '-select_streams', String(stream), '-count_packets', '-show_entries', 'stream=nb_read_packets', '-of', 'json', file];
}

/** Decodes one video stream and counts its frames (`nb_read_frames`): the fallback when packets give no count. */
export function countFramesArgs(file, stream) {
  assertStreamIndex(stream);

  return [...FILE_ONLY, ...FORMAT_ONLY, '-v', 'error', '-select_streams', String(stream), '-count_frames', '-show_entries', 'stream=nb_read_frames', '-of', 'json', file];
}

function assertStreamIndex(stream) {
  if (!Number.isInteger(stream) || stream < 0) {
    throw new RangeError('the video stream index must be a whole number of at least 0');
  }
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
 * @returns {{streamIndex: number, formatName: string|null, codec: string|null, width: number, height: number, pixFmt: string|null, fps: number, fpsExact: number, frames: number|null, durationS: number|null, hasAudio: boolean}|null}
 *   `streamIndex` is the index of the video stream in the container: every later step maps and counts that stream
 *   (the first stream may be an attached picture)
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
  if (!Number.isInteger(video.index) || video.index < 0) {
    return null;
  }
  const rate = rational(video.avg_frame_rate) ?? rational(video.r_frame_rate);
  if (!rate) {
    return null;
  }
  const frames = Number(video.nb_frames);

  return {
    streamIndex: video.index,
    formatName: typeof data?.format?.format_name === 'string' ? data.format.format_name : null,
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

/** Whether ffprobe's `format_name` (`mov,mp4,m4a,3gp,3g2,mj2`, `matroska,webm`) names a container of {@link CLIP_FORMATS}. */
export function isClipFormat(formatName) {
  return typeof formatName === 'string' && formatName.split(',').some((name) => CLIP_FORMATS.includes(name.trim()));
}

/** `nb_read_frames` (or `nb_read_packets`, with `field`) of a {@link countFramesArgs} answer, or null. */
export function parseCountedFrames(stdout, field = 'nb_read_frames') {
  try {
    const frames = Number(JSON.parse(stdout)?.streams?.[0]?.[field]);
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
 * Runs ffprobe on one file (already resolved inside MEDIA_ROOT by the caller). One call reads the streams (the
 * container must be one of {@link CLIP_FORMATS}); when the container has no frame count, a second call counts the
 * video packets (no decoding), and only when that gives nothing a third decodes the video and counts the frames,
 * all within what is left of the same time limit.
 *
 * `slots` (optional, `tryAcquire()` / `capacity` like `Slots` of hyperframes.mjs) limits the probes that ask for
 * it with `limited: true` — `POST /probe` and the submit-time checks of a character clip — to PROBE_CONCURRENCY at
 * once; a probe without a free slot is 503 `busy` + Retry-After (T18g L5). Probes made by a running job
 * (`limited` false) wait for no slot: the render concurrency already bounds them.
 *
 * Errors: 422 `invalid_media` (no video stream, unreadable file, a container outside the list, no countable
 * frame), 503 `busy`, 504 `probe_timeout`.
 */
export class MediaProber {
  /**
   * @param {{ffprobe: string[], timeoutMs?: number, slots?: {capacity: number, tryAcquire: () => (null|(() => void))}|null, retryAfterS?: number}} options
   */
  constructor({ ffprobe, timeoutMs = PROBE_TIMEOUT_MS, slots = null, retryAfterS = 1 }) {
    this.ffprobe = ffprobe;
    this.timeoutMs = timeoutMs;
    this.slots = slots;
    this.retryAfterS = retryAfterS;
  }

  /**
   * @param {string} file absolute path
   * @param {{signal?: AbortSignal, label?: string, limited?: boolean}} [options] `label` names the file in error messages
   * @returns {Promise<NonNullable<ReturnType<typeof parseMediaProbe>> & {frames: number}>}
   */
  async probe(file, { signal, label = 'path', limited = false } = {}) {
    const release = limited && this.slots ? this.slots.tryAcquire() : () => {};
    if (!release) {
      throw Object.assign(
        new HttpError(503, 'busy', `${this.slots.capacity} probe(s) already running; retry later`),
        { headers: { 'retry-after': String(this.retryAfterS) } },
      );
    }
    try {
      return await this.run(file, { signal, label });
    } finally {
      release();
    }
  }

  async run(file, { signal, label }) {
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
    if (!isClipFormat(parsed.formatName)) {
      throw invalid('invalid_media', `${label} is not an MP4, MOV, Matroska or WebM file (ffprobe says ${parsed.formatName ?? 'unknown'})`);
    }
    if (parsed.frames !== null) {
      return parsed;
    }
    const attempts = [
      [countPacketsArgs(file, parsed.streamIndex), 'nb_read_packets'],
      [countFramesArgs(file, parsed.streamIndex), 'nb_read_frames'],
    ];
    for (const [args, field] of attempts) {
      const remaining = deadline - Date.now();
      if (remaining <= 0) {
        throw timedOut(`${label} (counting frames)`, this.timeoutMs);
      }
      const counted = await runProcess(this.ffprobe, args, { timeoutMs: remaining, signal });
      if (counted.timedOut) {
        throw timedOut(`${label} (counting frames)`, this.timeoutMs);
      }
      if (counted.aborted) {
        throw new HttpError(499, 'cancelled', `${label}: probe cancelled`);
      }
      const frames = counted.code === 0 ? parseCountedFrames(counted.stdout, field) : null;
      if (frames !== null) {
        return { ...parsed, frames };
      }
    }

    throw invalid('invalid_media', `${label} has no decodable video frame`);
  }
}
