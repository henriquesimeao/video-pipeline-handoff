/**
 * How a character clip fills its scene (T18b; decision 104). Shared by the render service (lib/clip.mjs, which
 * pre-renders the fitted clip with FFmpeg) and the Remotion template; the HyperFrames template
 * (templates/hyperframes/character_clip/landscape/index.html) has the same function inline, and
 * tests/remotion-parity.test.mjs keeps the two equal.
 *
 * `rate = clip length / scene length`:
 * - `rate ≥ 1` (`trim`): the clip plays at 1× and is cut at the end of the scene (never sped up);
 * - `0.8 ≤ rate < 1` (`slow`): the clip is slowed down to last exactly the scene (at most 1.25× slower);
 * - `rate < 0.8` (`hold`): the clip plays at 0.8× and its last frame is held for the rest of the scene, with a
 *   slow zoom from 1.00 to {@link HOLD_ZOOM} (the template does the zoom, from `holdStartS` to the end).
 *
 * Plain JS without dependencies: it runs in Node (service, tests) and in the Remotion bundle.
 */

/** Slowest playback speed (a clip covers its slot when it is at least slot / 1.25 long; T18a uses the same rule). */
export const MIN_CLIP_SPEED = 0.8;
/** Scale reached at the end of a held last frame. */
export const HOLD_ZOOM = 1.04;
/**
 * Where the service puts the fitted clip in the copy of the scene folder it renders (both engines). The templates
 * play this file, not `clip`: it is the clip already slowed, trimmed or held, scaled and cropped to 1920×1080, at
 * the scene frame rate, with exactly the scene's frames and no audio.
 */
export const FITTED_CLIP = 'media/_fitted_clip.mp4';
/** Most frames a clip may have (≈ 1 h at 240 fps; a bank clip is seconds long). */
export const MAX_CLIP_FRAMES = 864_000;
const EPSILON = 1e-9;

/**
 * @param {{clipFrames: number, clipFps: number, sceneS: number}} input
 * @returns {{mode: 'trim'|'slow'|'hold', rate: number, speed: number, clipS: number, sceneS: number, playedS: number, holdStartS: number|null}|null}
 *   `speed` is the playback speed of the clip (1 or less), `playedS` how long the moving clip shows, `holdStartS`
 *   when the held frame starts (null unless `hold`); null when an input is not a positive finite number.
 */
export function clipFit({ clipFrames, clipFps, sceneS }) {
  const valid = (value) => typeof value === 'number' && Number.isFinite(value) && value > 0;
  if (!valid(clipFrames) || !valid(clipFps) || !valid(sceneS) || clipFrames < 1) {
    return null;
  }
  const clipS = clipFrames / clipFps;
  const rate = clipS / sceneS;
  if (rate >= 1 - EPSILON) {
    return { mode: 'trim', rate, speed: 1, clipS, sceneS, playedS: sceneS, holdStartS: null };
  }
  if (rate >= MIN_CLIP_SPEED - EPSILON) {
    return { mode: 'slow', rate, speed: rate, clipS, sceneS, playedS: sceneS, holdStartS: null };
  }
  const playedS = clipS / MIN_CLIP_SPEED;

  return { mode: 'hold', rate, speed: MIN_CLIP_SPEED, clipS, sceneS, playedS, holdStartS: playedS };
}
