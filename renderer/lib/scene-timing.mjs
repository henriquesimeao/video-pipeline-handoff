import { DURATION_DECIMALS, framesToSeconds } from './templates.mjs';

/**
 * Scene cuts, frame counts and fades of a long video (T14e: H1, M4; decisions 55, 90). Reference for T14c,
 * which ports it to PHP; the tests and the 50-scene integration test use it.
 *
 * Narration timeline (the pause rule of T09 §1): scene 0 speaks from 0; scene i > 0 starts after the pause
 * `p_i` that precedes it; `end_i = start_i + d_i`. A cut sits in the middle of each pause:
 *
 *   cut_0 = 0,  cut_i = end_{i−1} + p_i / 2 (0 < i < N),  cut_N = narration end + trailing pause
 *
 * so scene i covers [start_i − p_i/2, end_i + p_{i+1}/2]. Cuts are snapped to frames with
 * `F_i = round(cut_i × fps / 1000)` (cumulative, so rounding never adds up), scene i has `n_i = F_{i+1} − F_i`
 * frames, and its root `data-duration` is `n_i / fps` written with {@link DURATION_DECIMALS} decimals:
 * HyperFrames renders `ceil(data-duration × fps)` frames, which is exactly `n_i` (measured: README "Frames").
 *
 * Fades sit inside the pauses: scene i fades in over at most `p_i / 2` (0 for the first scene) and fades out over
 * at most `p_{i+1} / 2` (the last scene: at most the trailing pause), never more than `maxFadeMs`. The cut is
 * on a frame, so a fade may reach at most half a frame (≈ 17 ms at 30 fps) into the speech.
 *
 * @param {{durationsMs: number[], pausesBeforeMs: number[], trailingMs?: number, fps?: number, maxFadeMs?: number}} input
 *   `durationsMs[i]` audio length of scene i; `pausesBeforeMs[i]` pause before scene i (`[0]` is ignored)
 * @returns {{scenes: {index: number, cutStartMs: number, cutEndMs: number, startFrame: number, frames: number, dataDuration: string, fadeInMs: number, fadeOutMs: number, speechStartMs: number, speechEndMs: number}[], totalFrames: number, narrationMs: number, videoMs: number}}
 */
export function sceneTimeline({ durationsMs, pausesBeforeMs, trailingMs = 0, fps = 30, maxFadeMs = 350 }) {
  if (!Array.isArray(durationsMs) || durationsMs.length === 0 || !Array.isArray(pausesBeforeMs) || pausesBeforeMs.length !== durationsMs.length) {
    throw new RangeError('durationsMs and pausesBeforeMs must be lists of the same, non-zero length');
  }
  const values = [...durationsMs, ...pausesBeforeMs, trailingMs, maxFadeMs];
  if (!values.every((value) => Number.isFinite(value) && value >= 0) || !durationsMs.every((value) => value > 0)) {
    throw new RangeError('durations must be positive and pauses non-negative finite numbers of ms');
  }
  if (!Number.isInteger(fps) || fps < 1) {
    throw new RangeError('fps must be a positive integer');
  }

  const count = durationsMs.length;
  const starts = [];
  let clock = 0;
  for (let index = 0; index < count; index += 1) {
    if (index > 0) {
      clock += pausesBeforeMs[index];
    }
    starts.push(clock);
    clock += durationsMs[index];
  }
  const narrationMs = clock;
  const cuts = [0];
  for (let index = 1; index < count; index += 1) {
    cuts.push(starts[index - 1] + durationsMs[index - 1] + pausesBeforeMs[index] / 2);
  }
  cuts.push(narrationMs + trailingMs);

  const frameAt = (ms) => Math.round((ms * fps) / 1000);
  const scenes = [];
  for (let index = 0; index < count; index += 1) {
    const startFrame = frameAt(cuts[index]);
    const frames = frameAt(cuts[index + 1]) - startFrame;
    if (frames < 1) {
      throw new RangeError(`scene ${index} is shorter than one frame`);
    }
    const pauseAfter = index + 1 < count ? pausesBeforeMs[index + 1] / 2 : trailingMs;
    scenes.push({
      index,
      cutStartMs: cuts[index],
      cutEndMs: cuts[index + 1],
      startFrame,
      frames,
      dataDuration: framesToSeconds(frames, fps),
      fadeInMs: index === 0 ? 0 : Math.min(maxFadeMs, Math.floor(pausesBeforeMs[index] / 2)),
      fadeOutMs: Math.min(maxFadeMs, Math.floor(pauseAfter)),
      speechStartMs: starts[index],
      speechEndMs: starts[index] + durationsMs[index],
    });
  }
  const totalFrames = frameAt(cuts[count]);

  return { scenes, totalFrames, narrationMs, videoMs: (totalFrames * 1000) / fps };
}
