import { mkdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { runProcess } from '../../lib/process.mjs';

/**
 * Tiny real media for the assembly integration tests, generated with FFmpeg (nothing binary in the repo).
 */

async function ffmpeg(args) {
  const result = await runProcess(['ffmpeg'], ['-hide_banner', '-loglevel', 'error', '-y', ...args], { timeoutMs: 120_000 });
  if (result.code !== 0) {
    throw new Error(`ffmpeg failed: ${result.tail.join(' | ')}`);
  }
}

/** Speech windows of the fake narration (seconds): a 220 Hz tone inside them, silence outside. */
export const SPEECH = [[0.5, 2.0], [3.0, 4.5]];
export const NARRATION_HZ = 220;
export const MUSIC_HZ = 1760;

/**
 * @param {string} dir absolute folder under MEDIA_ROOT
 * @param {{scenes?: number, sceneSeconds?: number, size?: string, fps?: number, prefix?: string, frames?: number[], colours?: string[]}} [options]
 *   `frames`: exact frame count of each scene (overrides `scenes` and `sceneSeconds`)
 * @returns {Promise<string[]>} absolute scene paths
 */
export async function makeScenes(dir, { scenes = 3, sceneSeconds = 2, size = '1920x1080', fps = 30, prefix = 'scene', frames = null, colours = ['0x1e40af', '0xb91c1c', '0x15803d', '0xa16207'] } = {}) {
  await mkdir(dir, { recursive: true });
  const count = frames ? frames.length : scenes;
  const files = [];
  for (let index = 0; index < count; index += 1) {
    const file = path.join(dir, `${prefix}-${index + 1}.mp4`);
    const length = frames ? ['-frames:v', String(frames[index])] : [];
    await ffmpeg([
      '-f', 'lavfi', '-i', `color=c=${colours[index % colours.length]}:size=${size}:rate=${fps}${frames ? '' : `:duration=${sceneSeconds}`}`,
      ...length, '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '18', '-pix_fmt', 'yuv420p', '-an', file,
    ]);
    files.push(file);
  }

  return files;
}

/** 6 s mono 44.1 kHz WAV: a tone in the {@link SPEECH} windows (or `windows`), silence in the gaps. With `peaky`,
 * pink-noise bursts with a high crest factor instead (closer to speech: loudnorm has to hold the true peak). */
export async function makeNarration(file, seconds = 6, { peaky = false, windows = SPEECH } = {}) {
  await mkdir(path.dirname(file), { recursive: true });
  const gate = windows.map(([from, to]) => `between(t,${from},${to})`).join('+');
  const source = peaky
    ? `anoisesrc=color=pink:amplitude=0.9:sample_rate=44100:duration=${seconds}:seed=7`
    : `sine=frequency=${NARRATION_HZ}:sample_rate=44100:duration=${seconds}`;
  const shape = peaky ? 'lowpass=f=4000,tremolo=f=6:d=0.9,' : '';
  await ffmpeg([
    '-f', 'lavfi', '-i', source,
    '-af', `${shape}volume=0.5,volume='if(${gate},1,0)':eval=frame`, '-ac', '1', '-c:a', 'pcm_s16le', file,
  ]);
}

/** 4 s stereo 48 kHz MP3 "music" (a steady tone). */
export async function makeMusic(file, seconds = 4) {
  await mkdir(path.dirname(file), { recursive: true });
  await ffmpeg([
    '-f', 'lavfi', '-i', `sine=frequency=${MUSIC_HZ}:sample_rate=48000:duration=${seconds}`,
    '-af', 'volume=0.5', '-ac', '2', '-c:a', 'libmp3lame', '-b:a', '192k', file,
  ]);
}

/**
 * RMS level (dB) of the band around `hz` between `from` and `to` seconds of a file's audio.
 */
export async function bandLevelDb(file, hz, from, to) {
  const result = await runProcess(['ffmpeg'], [
    '-hide_banner', '-nostats', '-ss', String(from), '-t', String(to - from), '-i', file, '-map', '0:a:0',
    '-af', `bandpass=f=${hz}:width_type=q:width=8,bandpass=f=${hz}:width_type=q:width=8,astats=measure_perchannel=none:measure_overall=RMS_level`,
    '-f', 'null', '-',
  ], { timeoutMs: 60_000 });
  const match = result.tail.map((line) => /RMS level dB:\s*(-?[\d.]+|-inf)/.exec(line)).filter(Boolean).at(-1);
  if (!match) {
    throw new Error(`no RMS level in: ${result.tail.join(' | ')}`);
  }

  return match[1] === '-inf' ? -Infinity : Number(match[1]);
}

/**
 * Top-level MP4 box types in file order.
 */
export async function topLevelBoxes(file) {
  const data = await readFile(file);
  const boxes = [];
  let offset = 0;
  while (offset + 8 <= data.length) {
    let size = data.readUInt32BE(offset);
    const type = data.toString('latin1', offset + 4, offset + 8);
    if (size === 1) {
      size = Number(data.readBigUInt64BE(offset + 8));
    } else if (size === 0) {
      size = data.length - offset;
    }
    boxes.push(type);
    if (size < 8) {
      break;
    }
    offset += size;
  }

  return boxes;
}

/** Decoded frame count of the first video stream (ffprobe `-count_frames`). */
export async function countFrames(file) {
  const result = await runProcess(['ffprobe'], ['-v', 'error', '-select_streams', 'v:0', '-count_frames', '-show_entries', 'stream=nb_read_frames', '-of', 'csv=p=0', file], { timeoutMs: 120_000 });
  if (result.code !== 0) {
    throw new Error(`ffprobe failed: ${result.tail.join(' | ')}`);
  }

  return Number(result.stdout.trim());
}

/**
 * Average V (Cr) of every frame, in order (signalstats on a tiny scaled copy): tells red scenes (high V) from
 * blue ones (low V).
 */
export async function frameChroma(file) {
  const result = await runProcess(['ffmpeg'], [
    '-hide_banner', '-nostats', '-i', file, '-map', '0:v:0',
    '-vf', 'scale=32:18,signalstats,metadata=mode=print:key=lavfi.signalstats.VAVG:file=-', '-f', 'null', '-',
  ], { timeoutMs: 300_000, stdoutLimit: 16 * 1024 * 1024 });
  if (result.code !== 0) {
    throw new Error(`ffmpeg failed: ${result.tail.join(' | ')}`);
  }

  return [...result.stdout.matchAll(/lavfi\.signalstats\.VAVG=([\d.]+)/g)].map((match) => Number(match[1]));
}

/** Lengths of the runs of consecutive values on the same side of `threshold`. */
export function runLengths(values, threshold) {
  const runs = [];
  let previous = null;
  for (const value of values) {
    const side = value >= threshold;
    if (side === previous) {
      runs[runs.length - 1] += 1;
    } else {
      runs.push(1);
      previous = side;
    }
  }

  return runs;
}
