import { copyFile, cp, mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * HyperFrames scene templates (T14a): where they live and how a scene folder is assembled from one.
 * T14c does the same steps in PHP; this module is the reference used by the tests and the dev scripts.
 *
 * A scene folder is: the template variant's `index.html` (with every `data-duration` set to the scene length),
 * the shared folder as `_shared/`, and the scene's media under `media/`. The service adds `_vendor/gsap.min.js`.
 */

export const TEMPLATES_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'templates', 'hyperframes');
export const SHARED_DIR = '_shared';
/** HyperFrames scene templates. `lottie` exists only in HyperFrames (decision 107; not in REMOTION_TEMPLATES). */
export const TEMPLATE_KEYS = ['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip', 'lottie'];
export const VARIANTS = ['landscape'];

const DURATION_ATTRIBUTE = /\bdata-duration="[^"]*"/g;

/** Decimals written into `data-duration` (enough for `n / fps` to name exactly `n` frames; README, "Frames"). */
export const DURATION_DECIMALS = 6;

/**
 * Seconds as written into `data-duration`: a positive finite number, at most {@link DURATION_DECIMALS} decimals,
 * no exponent, no trailing zeros.
 */
export function formatSeconds(seconds) {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds <= 0 || seconds > 86_400) {
    throw new RangeError('duration must be a number of seconds between 0 (exclusive) and 86400');
  }
  const fixed = seconds.toFixed(DURATION_DECIMALS).replace(/\.?0+$/, '');
  if (Number(fixed) <= 0) {
    throw new RangeError('duration must be a number of seconds between 0 (exclusive) and 86400');
  }

  return fixed;
}

/**
 * `data-duration` for a scene of `frames` frames at `fps` (T14c rule, README "Frames"): `frames / fps` with
 * {@link DURATION_DECIMALS} decimals.
 */
export function framesToSeconds(frames, fps = 30) {
  if (!Number.isInteger(frames) || frames < 1 || !Number.isInteger(fps) || fps < 1) {
    throw new RangeError('frames and fps must be positive integers');
  }

  return formatSeconds(frames / fps);
}

/**
 * A template has exactly one `data-duration="…"`: the composition root's, which is the scene length (layers are
 * static, the GSAP timeline does the timing). HyperFrames reads it from the static HTML before any script runs,
 * so it must be written into the file: changing it from a script has no effect on the render length.
 *
 * @throws {Error} when the file does not have exactly one `data-duration` attribute
 */
export function setCompositionDuration(html, seconds) {
  const value = formatSeconds(seconds);
  const found = durationAttributes(html).length;
  if (found !== 1) {
    throw new Error(`a scene template must have exactly one data-duration attribute (found ${found})`);
  }

  return html.replace(DURATION_ATTRIBUTE, `data-duration="${value}"`);
}

/** Values of every `data-duration` attribute in the file, in order. */
export function durationAttributes(html) {
  return [...html.matchAll(/\bdata-duration="([^"]*)"/g)].map((match) => match[1]);
}

/**
 * Builds a scene folder from a template, as the Laravel side does (`HyperFramesTemplates::files()`): every file of
 * the variant folder (dot files and `_vendor/` left out; e.g. `lottie-fit.js` of the lottie template), `index.html`
 * with its `data-duration` set to the scene length, `_shared/`, and the media.
 *
 * @param {{key: string, variant?: string, targetDir: string, durationS: number, media?: Record<string, string>}} options
 *   `media` maps a name under `media/` (e.g. `image.jpg`) to the file to copy there
 * @returns {Promise<string>} the target folder
 */
export async function stageTemplate({ key, variant = 'landscape', targetDir, durationS, media = {} }) {
  if (!TEMPLATE_KEYS.includes(key) || !VARIANTS.includes(variant)) {
    throw new Error(`unknown template ${key}/${variant}`);
  }
  await mkdir(targetDir, { recursive: true });
  const variantDir = path.join(TEMPLATES_ROOT, key, variant);
  const html = await readFile(path.join(variantDir, 'index.html'), 'utf8');
  await cp(variantDir, targetDir, {
    recursive: true,
    filter: (source) => {
      const relative = path.relative(variantDir, source);
      return relative === '' || !relative.split(path.sep).some((segment) => segment.startsWith('.') || segment === '_vendor');
    },
  });
  await writeFile(path.join(targetDir, 'index.html'), setCompositionDuration(html, durationS));
  await cp(path.join(TEMPLATES_ROOT, SHARED_DIR), path.join(targetDir, SHARED_DIR), { recursive: true });
  for (const [name, source] of Object.entries(media)) {
    const target = path.join(targetDir, 'media', name);
    await mkdir(path.dirname(target), { recursive: true });
    await copyFile(source, target);
  }

  return targetDir;
}
