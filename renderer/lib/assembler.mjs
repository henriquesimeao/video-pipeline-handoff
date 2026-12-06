import { rename, rm, mkdir, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import {
  CONTROL, NARRATION_OVERRUN_FRAMES, concatList, isMp4Format, isProgressLine, loudnessMeasureArgs, loudnessWarnings,
  mixMeasureArgs, musicLoopPlan, musicUnitArgs, muxArgs, normalizationType, outputMeasureArgs, parseAudioProbe,
  parseEbur128Summary, parseGop, parseLoudnormJson, parseVideoProbe, probeAudioArgs, probeGopArgs, probeVideoArgs,
  progressSeconds, relativeMusicGainDb, videoArgs,
} from './assembly.mjs';
import { HttpError, invalid } from './errors.mjs';
import { ProcessFailed } from './hyperframes.mjs';
import { SERVICE_DIR, assertNotSymlink } from './paths.mjs';
import { TAIL_LINES, runProcess } from './process.mjs';
import { WORK_DIR } from './queue.mjs';

const PROBE_TIMEOUT_MS = 30_000;
const PROBE_CONCURRENCY = 4;
/** Lines of FFmpeg output kept for parsing a step's result (loudnorm JSON, ebur128 summary). */
const PARSE_LINES = 400;
/**
 * Share of the job's progress per step (the video encode dominates; audio passes decode and filter only).
 */
const WEIGHTS = { video: 0.65, narration: 0.02, music: 0.02, unit: 0.03, measure: 0.1, mux: 0.13, check: 0.05 };

function describe(label, result) {
  if (result.error) {
    return `${label}: could not start (${result.error.code ?? result.error.message})`;
  }
  if (result.timedOut) {
    return `${label}: timed out`;
  }
  if (result.aborted) {
    return `${label}: cancelled`;
  }

  return `${label}: exit ${result.code ?? result.signal}`;
}

/** `a/b` frame rate equal to the integer `fps` (exact rational check). */
function rateIs(rate, fps) {
  const match = /^(\d+)\/(\d+)$/.exec(rate);

  return Boolean(match) && Number(match[2]) > 0 && Number(match[1]) === fps * Number(match[2]);
}

const ms = (seconds) => Math.round(seconds * 1000);

/**
 * Final assembly of a long video (T14a/T14e, `POST /assemblies`; decisions 68, 75, 90). One child process per
 * step, argument arrays only, every input opened with `-protocol_whitelist file`, work files in
 * `renders/.service/<id>/work/`:
 *
 * 1. ffprobe every scene: MP4, same width, height and codec, frame rate = `fps`, frame count = the requested
 *    `frames` when given; narration and music probed (audio stream, music ≥ 1 s, loop plan, narration not
 *    longer than the video + {@link NARRATION_OVERRUN_FRAMES} frames). At submit (422) and again at start;
 * 2. scenes concatenated (concat demuxer, list written by the service) and re-encoded for delivery; the encoded
 *    frame count must equal the sum of the scenes' (`frame_mismatch`);
 * 3. loudness of the narration alone (ducking key level and music reference) and of the music track;
 * 4. music loop unit (crossfaded copies, built once) when the track is shorter than the video;
 * 5. loudness of the full mix (loudnorm pass 1);
 * 6. mix with loudnorm pass 2 (`linear=true`), AAC-LC, muxed with the video into a temporary MP4;
 * 7. EBU R128 measure and ffprobe of that file (a failed probe fails the job), then it is renamed over `output`.
 *
 * Cancelling (shutdown) kills the running step's process group; the queue marks the job interrompido.
 */
export class Assembler {
  /**
   * @param {{paths: import('./paths.mjs').MediaPaths, config: ReturnType<typeof import('./config.mjs').loadConfig>, assertFreeSpace: () => Promise<void>}} options
   */
  constructor({ paths, config, assertFreeSpace }) {
    this.paths = paths;
    this.config = config;
    this.assertFreeSpace = assertFreeSpace;
    this.serviceDir = paths.reservedPath(SERVICE_DIR);
  }

  /**
   * Absolute, existing inputs inside MEDIA_ROOT. Resolved paths (after symlinks) with control characters are
   * refused: the scene list is line based (M1).
   */
  async inputs(request) {
    const resolve = async (relative, field) => {
      const real = await this.paths.existing(relative, field, 'file');
      if (CONTROL.test(real)) {
        throw invalid('invalid_path', `${field} resolves to a path with control characters`);
      }
      return real;
    };
    const scenes = [];
    for (const [index, scene] of request.scenes.entries()) {
      scenes.push(await resolve(scene, `scenes[${index}]`));
    }

    return {
      scenes,
      narration: await resolve(request.narration, 'narration'),
      music: request.music ? await resolve(request.music, 'music') : null,
    };
  }

  async probe(args, signal) {
    return runProcess(this.config.commands.ffprobe, args, { timeoutMs: PROBE_TIMEOUT_MS, signal });
  }

  /**
   * ffprobe of every scene (a few at a time). Each must be an MP4 with a video stream at exactly `fps` and, when
   * the request gives one, exactly its `frames`; all must have the width, height and codec of the first one.
   *
   * @returns {Promise<{width: number, height: number, rate: string, codec: string|null, totalS: number, totalFrames: number|null}>}
   */
  async probeScenes(request, scenes, signal) {
    const labels = request.scenes.map((_, index) => `scenes[${index}]`);
    const probes = new Array(scenes.length);
    let next = 0;
    const worker = async () => {
      while (next < scenes.length) {
        const index = next;
        next += 1;
        const result = await this.probe(probeVideoArgs(scenes[index]), signal);
        const probe = result.code === 0 ? parseVideoProbe(result.stdout) : null;
        if (!probe) {
          throw invalid('invalid_media', `${labels[index]} is not a readable video (ffprobe found no video stream)`);
        }
        if (!isMp4Format(probe.formatName)) {
          throw invalid('invalid_media', `${labels[index]} is not an MP4 file (ffprobe format ${probe.formatName ?? 'unknown'})`);
        }
        probes[index] = probe;
      }
    };
    await Promise.all(Array.from({ length: Math.min(PROBE_CONCURRENCY, scenes.length) }, worker));

    const [first] = probes;
    for (const [index, probe] of probes.entries()) {
      if (probe.width !== first.width || probe.height !== first.height || probe.rate !== first.rate || probe.codec !== first.codec) {
        throw invalid(
          'scene_mismatch',
          `${labels[index]} is ${probe.width}x${probe.height} at ${probe.rate} fps (${probe.codec}); `
            + `${labels[0]} is ${first.width}x${first.height} at ${first.rate} fps (${first.codec}): every scene must match`,
        );
      }
      if (!rateIs(probe.rate, request.fps)) {
        throw invalid('fps_mismatch', `${labels[index]} is at ${probe.rate} fps; the assembly is at ${request.fps} fps`);
      }
      const expected = request.sceneFrames?.[index] ?? null;
      if (expected !== null && probe.frames !== expected) {
        throw invalid('frame_mismatch', `${labels[index]} has ${probe.frames ?? 'an unknown number of'} frames; ${expected} expected`);
      }
    }
    const known = probes.every((probe) => probe.frames !== null);

    return {
      width: first.width,
      height: first.height,
      rate: first.rate,
      codec: first.codec,
      totalS: probes.reduce((sum, probe) => sum + (probe.durationS ?? 0), 0),
      totalFrames: known ? probes.reduce((sum, probe) => sum + probe.frames, 0) : null,
    };
  }

  async audioDuration(file, label, signal) {
    const result = await this.probe(probeAudioArgs(file), signal);
    const probe = result.code === 0 ? parseAudioProbe(result.stdout) : null;
    if (!probe || probe.durationS === null) {
      throw invalid('invalid_media', `${label} is not a readable audio file (no audio stream)`);
    }

    return probe.durationS;
  }

  /**
   * Everything that can be checked before encoding (submit and job start): inputs, scenes, narration length,
   * music loop plan (M2, M3).
   */
  async plan(request, signal) {
    const inputs = await this.inputs(request);
    const scenes = await this.probeScenes(request, inputs.scenes, signal);
    const videoS = scenes.totalFrames !== null ? scenes.totalFrames / request.fps : scenes.totalS;
    const narrationS = await this.audioDuration(inputs.narration, 'narration', signal);
    if (ms(narrationS) > ms(videoS + NARRATION_OVERRUN_FRAMES / request.fps)) {
      throw invalid(
        'narration_longer_than_video',
        `narration is ${ms(narrationS)} ms, the scenes are ${ms(videoS)} ms (at most ${NARRATION_OVERRUN_FRAMES} frames longer is allowed)`,
      );
    }
    let musicS = null;
    let loop = null;
    if (inputs.music) {
      musicS = await this.audioDuration(inputs.music, 'music', signal);
      loop = musicLoopPlan(musicS, videoS, request.musicCrossfadeMs / 1000);
    }

    return { inputs, scenes, videoS, narrationS, musicS, loop };
  }

  /**
   * Checks before queueing (submit): inputs exist inside MEDIA_ROOT, scenes match and have the requested frames,
   * narration and music are usable, output is writable. Costs one ffprobe per scene (≈ 30–50 ms each, 4 at a
   * time: about 15–25 s for 2000 scenes, L10), plus two for the audio.
   */
  async validate(request) {
    await this.plan(request);
    await this.paths.writable(request.output, 'output');
  }

  /**
   * Runs one FFmpeg step, reporting progress inside [base, base + weight) of the job.
   *
   * @returns {Promise<string[]>} the last {@link PARSE_LINES} non-progress lines of its output
   */
  async ffmpeg(label, args, { hooks, deadline, base, weight, totalS, tail }) {
    const remaining = deadline - Date.now();
    if (remaining <= 0) {
      throw new ProcessFailed(`${label}: timed out (RENDER_TIMEOUT_S)`, [...tail]);
    }
    const lines = [];
    const result = await runProcess(this.config.commands.ffmpeg, args, {
      timeoutMs: remaining,
      signal: hooks.signal,
      onLine: (line) => {
        const seconds = progressSeconds(line);
        if (seconds !== null) {
          hooks.progress(base + weight * (totalS > 0 ? Math.min(1, seconds / totalS) : 0));
          return;
        }
        if (isProgressLine(line)) {
          return;
        }
        lines.push(line);
        if (lines.length > PARSE_LINES) {
          lines.shift();
        }
        tail.push(`[${label}] ${line}`);
        if (tail.length > TAIL_LINES) {
          tail.shift();
        }
        hooks.log([...tail]);
      },
    });
    if (result.code !== 0) {
      const last = lines.at(-1);
      throw new ProcessFailed(`${describe(label, result)}${last ? ` — ${last}` : ''}`, [...tail]);
    }
    hooks.progress(base + weight);

    return lines;
  }

  /**
   * Integrated loudness (LUFS) of one file from a loudnorm analysis; null when not finite (silence).
   */
  async integratedLufs(label, file, step) {
    const value = Number(parseLoudnormJson(await this.ffmpeg(label, loudnessMeasureArgs(file), step))?.input_i);

    return Number.isFinite(value) ? value : null;
  }

  /**
   * Runs one assembly job (called by the queue).
   *
   * @param {ReturnType<typeof import('./assembly.mjs').parseAssemblyRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async assemble(request, hooks) {
    const deadline = Date.now() + this.config.renderTimeoutMs;
    const planned = await this.plan(request, hooks.signal);
    const { inputs, scenes, narrationS, musicS, loop } = planned;
    await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();

    const workDir = path.join(this.serviceDir, request.id, WORK_DIR);
    await rm(workDir, { recursive: true, force: true });
    await mkdir(workDir, { recursive: true });
    const tail = [];
    const step = (base, weight, totalS) => ({ hooks, deadline, base, weight, totalS, tail });

    try {
      // 2. Video, then its frame count against the scenes'.
      const list = path.join(workDir, 'scenes.ffconcat');
      await writeFile(list, concatList(inputs.scenes));
      const video = path.join(workDir, 'video.mp4');
      let at = 0;
      await this.ffmpeg('video', videoArgs(request, { list, output: video }), step(at, WEIGHTS.video, planned.videoS));
      at += WEIGHTS.video;
      const videoProbe = parseVideoProbe((await this.probe(probeVideoArgs(video), hooks.signal)).stdout);
      if (!videoProbe?.durationS) {
        throw new ProcessFailed('video: the encoded video has no readable duration', [...tail]);
      }
      if (scenes.totalFrames !== null && videoProbe.frames !== scenes.totalFrames) {
        throw Object.assign(
          new ProcessFailed(`frame_mismatch: the encoded video has ${videoProbe.frames ?? 'an unknown number of'} frames; the scenes have ${scenes.totalFrames}`, [...tail]),
          { code: 'frame_mismatch' },
        );
      }
      const videoFrames = videoProbe.frames;
      const videoS = videoFrames !== null ? videoFrames / request.fps : videoProbe.durationS;

      // 3. Loudness of the narration (ducking key, music reference) and of the music track (M5).
      const narrationLufs = await this.integratedLufs('narration', inputs.narration, step(at, WEIGHTS.narration, narrationS));
      at += WEIGHTS.narration;
      let music = null;
      let musicLooped = false;
      let gainDb = request.musicGainDb;
      if (inputs.music) {
        const musicLufs = await this.integratedLufs('music', inputs.music, step(at, WEIGHTS.music, musicS));
        gainDb = relativeMusicGainDb(narrationLufs, musicLufs, request.musicGainDb);
        // 4. One loop unit, built once (L6).
        music = inputs.music;
        if (loop.copies > 1) {
          music = path.join(workDir, 'music-loop.flac');
          const unitS = loop.unitCopies * musicS - (loop.unitCopies - 1) * loop.crossfadeS;
          await this.ffmpeg('music-loop', musicUnitArgs(inputs.music, loop, music), step(at + WEIGHTS.music, WEIGHTS.unit, unitS));
          musicLooped = true;
        }
      }
      at += WEIGHTS.music + WEIGHTS.unit;

      // 5. Loudness of the mix.
      const mix = { narration: inputs.narration, music, musicLooped, videoS, musicGainDb: gainDb, narrationLufs };
      const measured = parseLoudnormJson(await this.ffmpeg('loudness', mixMeasureArgs(request, mix), step(at, WEIGHTS.measure, videoS)));
      at += WEIGHTS.measure;
      if (!measured) {
        throw new ProcessFailed('loudness: loudnorm printed no measurement', [...tail]);
      }

      // 6. Mix, loudness, AAC, mux.
      const partial = path.join(workDir, 'output.mp4');
      const muxLines = await this.ffmpeg('mux', muxArgs(request, { ...mix, video, measured, output: partial }), step(at, WEIGHTS.mux, videoS));
      at += WEIGHTS.mux;
      const type = normalizationType(parseLoudnormJson(muxLines));

      // 7. Measure and probe the delivered file, then move it into place.
      const loudness = parseEbur128Summary(await this.ffmpeg('check', outputMeasureArgs(partial), step(at, WEIGHTS.check, videoS)));
      const finalResult = await this.probe(probeVideoArgs(partial), hooks.signal);
      const final = finalResult.code === 0 ? parseVideoProbe(finalResult.stdout) : null;
      if (!final?.durationS) {
        throw new ProcessFailed('check: the delivered file could not be probed', [...tail]);
      }
      if (videoFrames !== null && final.frames !== videoFrames) {
        throw new ProcessFailed(`check: the delivered file has ${final.frames} frames; the video has ${videoFrames}`, [...tail]);
      }
      const gop = parseGop((await this.probe(probeGopArgs(partial, request.gop * 2 + 2), hooks.signal)).stdout);
      const { size } = await stat(partial);

      const target = await this.paths.writable(request.output, 'output');
      await assertNotSymlink(target, 'output');
      await rename(partial, target);

      const videoMs = ms(videoS);
      const narrationMs = ms(narrationS);

      return {
        output: this.paths.relative(target),
        duration_ms: ms(final.durationS),
        frames: final.frames,
        size_bytes: size,
        narration_ms: narrationMs,
        padded_ms: Math.max(0, videoMs - narrationMs),
        trimmed_ms: Math.max(0, narrationMs - videoMs),
        music_gain_db: inputs.music ? Number(gainDb.toFixed(2)) : null,
        loudness: { ...loudness, normalization_type: type },
        warnings: loudnessWarnings(loudness, request.loudness),
        video: {
          codec: final.codec,
          profile: final.profile,
          width: final.width,
          height: final.height,
          fps: final.fps,
          gop,
        },
        log_tail: [...tail],
      };
    } catch (error) {
      if (error instanceof HttpError && !error.tail) {
        error.tail = [...tail];
      }
      throw error;
    } finally {
      await rm(workDir, { recursive: true, force: true });
    }
  }
}
