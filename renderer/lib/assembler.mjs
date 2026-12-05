import { rename, rm, mkdir, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import {
  concatList, isProgressLine, mixMeasureArgs, musicLoopPlan, muxArgs, narrationMeasureArgs, outputMeasureArgs,
  parseAudioProbe, parseEbur128Summary, parseGop, parseLoudnormJson, parseVideoProbe, probeAudioArgs, probeGopArgs,
  probeVideoArgs, progressSeconds, videoArgs,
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
const WEIGHTS = { video: 0.7, narration: 0.02, measure: 0.1, mux: 0.13, check: 0.05 };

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

/**
 * Final assembly of a long video (T14a, `POST /assemblies`; decisions 68, 75, 90). One child process per step,
 * argument arrays only, work files in `renders/.service/<id>/work/`:
 *
 * 1. ffprobe every scene: same width, height and frame rate (and codec), else 422 at submit / failed at start;
 * 2. scenes concatenated (concat demuxer, list written by the service) and re-encoded for delivery;
 * 3. loudness of the narration alone (sets the ducking key level);
 * 4. loudness of the full mix (loudnorm pass 1);
 * 5. mix with loudnorm pass 2 (`linear=true`), AAC-LC, muxed with the video into a temporary MP4;
 * 6. EBU R128 measure and ffprobe of that file, then it is renamed over `output`.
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
   * Absolute, existing inputs inside MEDIA_ROOT.
   */
  async inputs(request) {
    const scenes = [];
    for (const [index, scene] of request.scenes.entries()) {
      scenes.push(await this.paths.existing(scene, `scenes[${index}]`, 'file'));
    }

    return {
      scenes,
      narration: await this.paths.existing(request.narration, 'narration', 'file'),
      music: request.music ? await this.paths.existing(request.music, 'music', 'file') : null,
    };
  }

  async probe(args, signal) {
    return runProcess(this.config.commands.ffprobe, args, { timeoutMs: PROBE_TIMEOUT_MS, signal });
  }

  /**
   * ffprobe of every scene (a few at a time). All must have a video stream with the same width, height, frame
   * rate and codec as the first one (the concat demuxer needs one format; the frame rate is checked as the
   * exact rational).
   *
   * @returns {Promise<{width: number, height: number, rate: string, codec: string|null, totalS: number}>}
   */
  async probeScenes(scenes, labels, signal) {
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
    }

    return {
      width: first.width,
      height: first.height,
      rate: first.rate,
      codec: first.codec,
      totalS: probes.reduce((sum, probe) => sum + (probe.durationS ?? 0), 0),
    };
  }

  /**
   * Checks before queueing (submit): inputs exist inside MEDIA_ROOT, scenes match, output is writable.
   */
  async validate(request) {
    const inputs = await this.inputs(request);
    await this.probeScenes(inputs.scenes, request.scenes.map((_, index) => `scenes[${index}]`));
    await this.paths.writable(request.output, 'output');
  }

  async audioDuration(file, label, signal) {
    const result = await this.probe(probeAudioArgs(file), signal);
    const probe = result.code === 0 ? parseAudioProbe(result.stdout) : null;
    if (!probe || probe.durationS === null) {
      throw invalid('invalid_media', `${label} is not a readable audio file`);
    }

    return probe.durationS;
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
   * Runs one assembly job (called by the queue).
   *
   * @param {ReturnType<typeof import('./assembly.mjs').parseAssemblyRequest>} request
   * @param {{signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}} hooks
   */
  async assemble(request, hooks) {
    const deadline = Date.now() + this.config.renderTimeoutMs;
    const inputs = await this.inputs(request);
    const scenes = await this.probeScenes(inputs.scenes, request.scenes.map((_, index) => `scenes[${index}]`), hooks.signal);
    await this.paths.writable(request.output, 'output');
    await this.assertFreeSpace();
    const narrationS = await this.audioDuration(inputs.narration, 'narration', hooks.signal);
    const musicS = inputs.music ? await this.audioDuration(inputs.music, 'music', hooks.signal) : null;

    const workDir = path.join(this.serviceDir, request.id, WORK_DIR);
    await rm(workDir, { recursive: true, force: true });
    await mkdir(workDir, { recursive: true });
    const tail = [];
    const step = (base, weight, totalS) => ({ hooks, deadline, base, weight, totalS, tail });

    try {
      // 2. Video.
      const list = path.join(workDir, 'scenes.ffconcat');
      await writeFile(list, concatList(inputs.scenes));
      const video = path.join(workDir, 'video.mp4');
      let at = 0;
      await this.ffmpeg('video', videoArgs(request, { list, output: video }), step(at, WEIGHTS.video, scenes.totalS));
      at += WEIGHTS.video;
      const videoProbe = parseVideoProbe((await this.probe(probeVideoArgs(video), hooks.signal)).stdout);
      if (!videoProbe?.durationS) {
        throw new ProcessFailed('video: the encoded video has no readable duration', [...tail]);
      }
      const videoS = videoProbe.durationS;

      // 3–4. Loudness of the narration (ducking key) and of the mix.
      const narrationLines = await this.ffmpeg('narration', narrationMeasureArgs(inputs.narration), step(at, WEIGHTS.narration, narrationS));
      at += WEIGHTS.narration;
      const narrationLufs = Number(parseLoudnormJson(narrationLines)?.input_i);
      const loop = inputs.music ? musicLoopPlan(musicS, videoS, request.musicCrossfadeMs / 1000) : { copies: 0, crossfadeS: 0 };
      const mix = { narration: inputs.narration, music: inputs.music, videoS, copies: loop.copies, crossfadeS: loop.crossfadeS, narrationLufs };
      const measured = parseLoudnormJson(await this.ffmpeg('loudness', mixMeasureArgs(request, mix), step(at, WEIGHTS.measure, videoS)));
      at += WEIGHTS.measure;
      if (!measured) {
        throw new ProcessFailed('loudness: loudnorm printed no measurement', [...tail]);
      }

      // 5. Mix, loudness, AAC, mux.
      const partial = path.join(workDir, 'output.mp4');
      await this.ffmpeg('mux', muxArgs(request, { ...mix, video, measured, output: partial }), step(at, WEIGHTS.mux, videoS));
      at += WEIGHTS.mux;

      // 6. Measure and probe the delivered file, then move it into place.
      const loudness = parseEbur128Summary(await this.ffmpeg('check', outputMeasureArgs(partial), step(at, WEIGHTS.check, videoS)));
      const final = parseVideoProbe((await this.probe(probeVideoArgs(partial), hooks.signal)).stdout);
      const gop = parseGop((await this.probe(probeGopArgs(partial, request.gop * 2 + 2), hooks.signal)).stdout);
      const { size } = await stat(partial);

      const target = await this.paths.writable(request.output, 'output');
      await assertNotSymlink(target, 'output');
      await rename(partial, target);

      return {
        output: this.paths.relative(target),
        duration_ms: final?.durationS ? Math.round(final.durationS * 1000) : null,
        size_bytes: size,
        loudness,
        video: {
          codec: final?.codec ?? null,
          profile: final?.profile ?? null,
          width: final?.width ?? null,
          height: final?.height ?? null,
          fps: final?.fps ?? null,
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
