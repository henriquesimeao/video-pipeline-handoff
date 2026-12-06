/*
 * Fit of a Lottie animation to a scene (decision 107; T22b). Pure functions, no imports: the same file runs in Node
 * (renderer/lib/lottie-fit.mjs, unit tests) and in the page (renderer/templates/hyperframes/lottie/landscape/lottie-fit.js,
 * a byte-identical copy imported by the template's module script; tests/lottie-fit.test.mjs fails when they differ).
 * Refresh the copy after a change:
 *   cp renderer/lib/lottie-fit.mjs renderer/templates/hyperframes/lottie/landscape/lottie-fit.js
 *
 * Names: animation length `a = animationFrames / animationFps`, scene length `s = sceneFrames / fps` (the frames
 * HyperFrames renders for the root data-duration), `rate = a / s`.
 *
 * - `loop` (`loopable`): natural speed, frame = (t × animationFps) mod animationFrames, whatever the rate;
 * - `stretch` (0.8 ≤ rate ≤ 1.25): played at `rate`× (t × animationFps × rate = t × animationFrames / s), so the
 *   animation lasts exactly the scene: slowed down to 0.8× at most, sped up to 1.25× at most;
 * - `cut` (rate > 1.25): natural speed, the scene ends before the animation does;
 * - `hold` (rate < 0.8): played at 0.8×, then its last frame is held until the end of the scene.
 *
 * The frame is a function of the scene time `t` alone (never a player clock), may be fractional (the player
 * interpolates), and is at most `animationFrames − 1`.
 */

/** Slowest playback of a non-loopable animation (and the speed of `hold`). */
export const LOTTIE_MIN_SPEED = 0.8;
/** Fastest playback of a non-loopable animation. */
export const LOTTIE_MAX_SPEED = 1.25;
/** Most frames an animation may have (T22a refuses more: 20 min at 30 fps). */
export const LOTTIE_MAX_FRAMES = 36000;

/** Tolerance of the rate boundaries (float error of frames / fps). */
const BOUNDARY_EPSILON = 1e-9;
/** A frame this close to a whole number is that number (t × fps of a whole frame is not exact in floats). */
const SNAP_EPSILON = 1e-6;

/**
 * Frames HyperFrames renders for a root `data-duration` (seconds) at `fps`: `ceil(seconds × fps)` with its float
 * tolerance (README "Frames"; same rule as lib/composition.mjs framesForDuration).
 */
export function sceneFramesFor(seconds, fps) {
  return Math.max(1, Math.ceil(seconds * fps - 1e-4));
}

/**
 * @param {{animationFrames: number, animationFps: number, sceneFrames: number, fps: number, loopable?: boolean}} input
 * @returns {{mode: 'loop'|'stretch'|'cut'|'hold', speed: number, rate: number, animationFrames: number, animationFps: number, sceneS: number, holdFromS: number|null}|null}
 *   null when an input is not a positive finite number (or `animationFrames` / `sceneFrames` not whole)
 */
export function lottieFit({ animationFrames, animationFps, sceneFrames, fps, loopable = false }) {
  const valid = Number.isInteger(animationFrames) && animationFrames >= 1 && animationFrames <= LOTTIE_MAX_FRAMES
    && typeof animationFps === 'number' && Number.isFinite(animationFps) && animationFps > 0
    && Number.isInteger(sceneFrames) && sceneFrames >= 1
    && typeof fps === 'number' && Number.isFinite(fps) && fps > 0;
  if (!valid) {
    return null;
  }
  const animationS = animationFrames / animationFps;
  const sceneS = sceneFrames / fps;
  const rate = animationS / sceneS;
  const plan = (mode, speed, holdFromS = null) => ({ mode, speed, rate, animationFrames, animationFps, sceneS, holdFromS });

  if (loopable === true) {
    return plan('loop', 1);
  }
  if (rate > LOTTIE_MAX_SPEED + BOUNDARY_EPSILON) {
    return plan('cut', 1);
  }
  if (rate >= LOTTIE_MIN_SPEED - BOUNDARY_EPSILON) {
    return plan('stretch', rate);
  }

  // The last frame (animationFrames − 1) is reached at this time and held from there.
  return plan('hold', LOTTIE_MIN_SPEED, (animationFrames - 1) / (animationFps * LOTTIE_MIN_SPEED));
}

function snap(value) {
  const whole = Math.round(value);

  return Math.abs(value - whole) < SNAP_EPSILON ? whole : value;
}

/**
 * Animation frame shown at scene time `t` (seconds from the start of the scene) by a {@link lottieFit} plan:
 * between 0 and `animationFrames − 1`, possibly fractional.
 */
export function lottieFrameAt(plan, t) {
  const time = typeof t === 'number' && Number.isFinite(t) && t > 0 ? t : 0;
  const last = plan.animationFrames - 1;
  let frame = snap(time * plan.animationFps * plan.speed);
  if (plan.mode === 'loop') {
    frame %= plan.animationFrames;
  }

  return Math.min(Math.max(0, frame), last);
}
