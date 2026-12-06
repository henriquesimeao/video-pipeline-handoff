import { lstat } from 'node:fs/promises';
import path from 'node:path';
import { HttpError, invalid } from './errors.mjs';
import { LOTTIE_MAX_FRAMES } from './lottie-fit.mjs';

/**
 * `lottie` scenes (T22b; decision 107), HyperFrames only. The page (templates/hyperframes/lottie/landscape/) plays the
 * animation with dotLottie from `_vendor/dotlottie/` and fits it with lottie-fit.js; the service:
 *
 * - checks the variables T22a sends ({@link lottieVariables}) and that the animation file is a regular file of the
 *   scene folder, at submit (422) and again when the job starts;
 * - writes `_vendor/dotlottie/` next to `_vendor/gsap.min.js` (lib/composition.mjs installVendor), refusing the job
 *   (503 `engine_unavailable`) when the image has no verified dotLottie files (`/health` `dotlottie` null).
 */

export const LOTTIE_TEMPLATE = 'lottie';
export const LOTTIE_LAYOUTS = ['full', 'right'];
const ANIMATION = /^media\/[A-Za-z0-9_][A-Za-z0-9._-]*(\/[A-Za-z0-9_][A-Za-z0-9._-]*)*\.(json|lottie)$/;

/**
 * `animation`, `animation_frames`, `animation_fps`, `loopable`, `layout` of a lottie request, checked (422
 * `invalid_value` otherwise). `animation_frames` must be a JSON integer and `animation_fps` a JSON number, as
 * `clip_frames`/`clip_fps` (T18g); `loopable` and `layout` are optional (false, `full`).
 *
 * @param {Record<string, unknown>|null} variables
 * @returns {{animation: string, animationFrames: number, animationFps: number, loopable: boolean, layout: string}}
 */
export function lottieVariables(variables) {
  const v = variables ?? {};
  const animation = typeof v.animation === 'string' ? v.animation.trim() : '';
  if (!ANIMATION.test(animation) || animation.split('/').includes('..')) {
    throw invalid('invalid_value', 'variables.animation must be a media/….json or media/….lottie file of the scene folder, e.g. media/animation.json');
  }
  const animationFrames = v.animation_frames;
  if (!Number.isInteger(animationFrames) || animationFrames < 1 || animationFrames > LOTTIE_MAX_FRAMES) {
    throw invalid('invalid_value', `variables.animation_frames must be an integer between 1 and ${LOTTIE_MAX_FRAMES} (op − ip of the animation)`);
  }
  const animationFps = v.animation_fps;
  if (typeof animationFps !== 'number' || !Number.isFinite(animationFps) || animationFps <= 0 || animationFps > 240) {
    throw invalid('invalid_value', 'variables.animation_fps must be a number above 0 and at most 240 (fr of the animation)');
  }
  if (v.loopable !== undefined && v.loopable !== null && typeof v.loopable !== 'boolean') {
    throw invalid('invalid_value', 'variables.loopable must be true or false');
  }
  if (v.layout !== undefined && v.layout !== null && !LOTTIE_LAYOUTS.includes(v.layout)) {
    throw invalid('invalid_value', `variables.layout must be one of ${LOTTIE_LAYOUTS.join(', ')}`);
  }

  return { animation, animationFrames, animationFps, loopable: v.loopable === true, layout: v.layout ?? 'full' };
}

/**
 * Checks a lottie scene before rendering: variables, the animation file (a regular file inside the scene folder,
 * which is already known to hold no symlink) and the dotLottie files of the image.
 *
 * @param {{compositionDir: string, variables: Record<string, unknown>|null, dotlottieVersion: string|null}} scene
 *   `compositionDir` absolute (resolved by the caller)
 */
export async function checkLottieScene({ compositionDir, variables, dotlottieVersion }) {
  const { animation } = lottieVariables(variables);
  const info = await lstat(path.join(compositionDir, ...animation.split('/'))).catch(() => null);
  if (!info) {
    throw invalid('not_found', `variables.animation does not exist in the scene folder: ${animation}`);
  }
  if (!info.isFile()) {
    throw invalid('invalid_path', `variables.animation is not a regular file: ${animation}`);
  }
  if (!dotlottieVersion) {
    throw new HttpError(503, 'engine_unavailable', 'dotLottie is not available in the renderer image (no verified files in DOTLOTTIE_DIR); lottie scenes cannot render');
  }
}
