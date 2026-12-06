import { randomUUID } from 'node:crypto';
import { copyFile, link, lstat, mkdir, readdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { HttpError } from './errors.mjs';
import { DOTLOTTIE_DEST, DOTLOTTIE_FILES, THREE_DEST, THREE_FILES } from './vendor.mjs';

export const VENDOR_DIR = '_vendor';
export const GSAP_NAME = 'gsap.min.js';

/** Vendor packages a page may get under `_vendor/<dest>/`, by the option name of {@link installVendor}. */
const PACKAGES = {
  dotlottie: { dest: DOTLOTTIE_DEST, files: DOTLOTTIE_FILES },
  three: { dest: THREE_DEST, files: THREE_FILES },
};

async function lstatOrNull(entry) {
  return lstat(entry).catch((error) => (error.code === 'ENOENT' || error.code === 'ENOTDIR' ? null : Promise.reject(error)));
}

/**
 * Writes the image's GSAP build to `<composition>/_vendor/gsap.min.js` (overwriting), so compositions load it
 * with `<script src="_vendor/gsap.min.js">` and never reach a CDN. With `dotlottieDir` (a `lottie` page, T22b) it
 * also writes the dotLottie files ({@link DOTLOTTIE_FILES}) to `<composition>/_vendor/dotlottie/`; with `threeDir`
 * (a `generated_animation` page, T24b) the three.js files ({@link THREE_FILES}) to `<composition>/_vendor/three/`.
 *
 * Refuses (422) what is not the service's to overwrite: a `_vendor` that is a symlink or not a folder, a symlink at
 * `_vendor/gsap.min.js`, a package folder (`_vendor/dotlottie`, `_vendor/three`) that is a symlink or not a folder,
 * or one holding anything other than that package's files as regular files (a copy would be written through a
 * link, or mix with someone else's files).
 *
 * @param {string} compositionDir
 * @param {string} gsapFile
 * @param {{dotlottieDir?: string|null, threeDir?: string|null}} [options]
 */
export async function installVendor(compositionDir, gsapFile, { dotlottieDir = null, threeDir = null } = {}) {
  const sources = { dotlottie: dotlottieDir, three: threeDir };
  await assertOwnVendor(compositionDir, { dotlottie: Boolean(dotlottieDir), three: Boolean(threeDir) });
  const vendorDir = path.join(compositionDir, VENDOR_DIR);
  const target = path.join(vendorDir, GSAP_NAME);
  await mkdir(vendorDir, { recursive: true });
  await copyFile(gsapFile, target);
  for (const [option, source] of Object.entries(sources)) {
    if (!source) {
      continue;
    }
    const { dest, files } = PACKAGES[option];
    const packageTarget = path.join(vendorDir, dest);
    await mkdir(packageTarget, { recursive: true });
    await removeLeftoverTemps(packageTarget, files);
    for (const name of files) {
      await replaceFile(path.join(source, name), path.join(packageTarget, name));
    }
  }
}

/**
 * Temporary name of a vendor file being written (`.index.js.<32 hex>.tmp`); see {@link replaceFile}.
 *
 * @param {string[]} files
 */
function tempPattern(files) {
  return new RegExp(`^\\.(${files.map((name) => name.replace(/\./g, '\\.')).join('|')})\\.[0-9a-f]{32}\\.tmp$`);
}

/**
 * Copies `source` over `target` through a temporary name in the same folder and renames it into place: the old
 * entry is replaced, never written in place, so a mirrored folder whose files are hard links to another copy
 * (the data shared with the original) is not changed, and a reader never sees a half-written file.
 */
async function replaceFile(source, target) {
  const temp = path.join(path.dirname(target), `.${path.basename(target)}.${randomUUID().replace(/-/g, '')}.tmp`);
  try {
    await copyFile(source, temp);
    await rename(temp, target);
  } catch (error) {
    await rm(temp, { force: true });
    throw error;
  }
}

/** Temporary files that a killed service left behind in a vendor package folder (they are ours to remove). */
async function removeLeftoverTemps(dir, files) {
  const pattern = tempPattern(files);
  for (const entry of await readdir(dir, { withFileTypes: true })) {
    if (pattern.test(entry.name) && entry.isFile()) {
      await rm(path.join(dir, entry.name), { force: true });
    }
  }
}

/**
 * The checks of {@link installVendor} without writing anything (also run at submit, so a refused folder is a 422
 * before the job is queued): `_vendor` and `_vendor/gsap.min.js` are not symlinks, `_vendor` is a folder, and with
 * `dotlottie` / `three` the `_vendor/dotlottie/` / `_vendor/three/` folder is ours. With `exclusive` (a
 * generated_animation page, T24b), `_vendor` may hold nothing but GSAP and the folders of the packages asked for:
 * the page may load any file under `_vendor/`, so nothing the service did not write may sit there.
 *
 * @param {string} compositionDir
 * @param {{dotlottie?: boolean, three?: boolean, exclusive?: boolean}} [options]
 */
export async function assertOwnVendor(compositionDir, { dotlottie = false, three = false, exclusive = false } = {}) {
  const vendorDir = path.join(compositionDir, VENDOR_DIR);
  const target = path.join(vendorDir, GSAP_NAME);
  for (const entry of [vendorDir, target]) {
    const info = await lstatOrNull(entry);
    if (info?.isSymbolicLink()) {
      throw new HttpError(422, 'path_escape', `${VENDOR_DIR}/${entry === target ? GSAP_NAME : ''} must not be a symlink`);
    }
    if (entry === vendorDir && info && !info.isDirectory()) {
      throw new HttpError(422, 'invalid_path', `${VENDOR_DIR} exists and is not a folder; remove it (the service writes it)`);
    }
  }
  const wanted = Object.entries({ dotlottie, three }).filter(([, on]) => on).map(([option]) => PACKAGES[option]);
  for (const { dest, files } of wanted) {
    await assertOwnPackage(path.join(vendorDir, dest), files);
  }
  if (exclusive && await lstatOrNull(vendorDir)) {
    const allowed = new Map([[GSAP_NAME, 'file'], ...wanted.map(({ dest }) => [dest, 'directory'])]);
    for (const entry of await readdir(vendorDir, { withFileTypes: true })) {
      const kind = allowed.get(entry.name);
      if (!(kind === 'file' ? entry.isFile() : kind === 'directory' ? entry.isDirectory() : false)) {
        throw new HttpError(422, 'invalid_path', `${VENDOR_DIR} holds ${entry.name}, which the service did not write; remove the folder (the service writes it)`);
      }
    }
  }
}

/**
 * A package folder of `_vendor/` is absent, or a real folder with nothing but that package's files, each a
 * regular file (what an earlier render wrote). Anything else is refused with 422.
 */
async function assertOwnPackage(dir, files) {
  const label = `${VENDOR_DIR}/${path.basename(dir)}`;
  const info = await lstatOrNull(dir);
  if (!info) {
    return;
  }
  if (info.isSymbolicLink()) {
    throw new HttpError(422, 'path_escape', `${label} must not be a symlink`);
  }
  if (!info.isDirectory()) {
    throw new HttpError(422, 'invalid_path', `${label} exists and is not a folder; remove it (the service writes it)`);
  }
  const temp = tempPattern(files);
  for (const entry of await readdir(dir, { withFileTypes: true })) {
    const ours = (files.includes(entry.name) || temp.test(entry.name)) && entry.isFile();
    if (!ours) {
      throw new HttpError(422, 'invalid_path', `${label} holds ${entry.name}, which the service did not write; remove the folder (the service writes it)`);
    }
  }
}

/**
 * `<script>` setting `window.__hfVariables`, the object the HyperFrames runtime merges over the declared
 * defaults in `window.__hyperframes.getVariables()` (what `render --variables` does). `<`, U+2028 and U+2029
 * are escaped so no value can close the script element.
 */
export function variablesScript(variables) {
  const json = JSON.stringify(variables)
    .replace(/</g, '\\u003c')
    .replace(/\u2028/g, '\\u2028')
    .replace(/\u2029/g, '\\u2029');

  return `<script>window.__hfVariables = Object.assign({}, window.__hfVariables, ${json});</script>`;
}

/**
 * Ranges `[start, end)` of HTML comments (`<!-- … -->`; an unterminated one runs to the end).
 */
function commentRanges(html) {
  return [...html.matchAll(/<!--[\s\S]*?(?:-->|$)/g)].map((match) => [match.index, match.index + match[0].length]);
}

/**
 * First match of `pattern` (global regex) that does not start inside an HTML comment, or null.
 */
function firstOutsideComments(html, pattern) {
  const comments = commentRanges(html);
  for (const match of html.matchAll(pattern)) {
    if (!comments.some(([start, end]) => match.index >= start && match.index < end)) {
      return match;
    }
  }

  return null;
}

/** Attributes of a start tag; quoted values may contain `>`. */
export const ATTRIBUTES = String.raw`((?:\s+[^\s"'>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>` + '`' + String.raw`]+))?)*)\s*\/?>`;

/** Start tag `<name …>` (global, case-insensitive). */
function tagPattern(name) {
  return new RegExp(`<${name}${ATTRIBUTES}`, 'gi');
}

/**
 * Puts the variables script first: right after `<head …>`, else after `<html …>`, else at the start.
 * Tags inside HTML comments are skipped (a commented-out `<head>` must not receive the script).
 */
export function injectVariables(html, variables) {
  const script = variablesScript(variables);
  for (const tag of [tagPattern('head'), tagPattern('html')]) {
    const match = firstOutsideComments(html, tag);
    if (match) {
      const end = match.index + match[0].length;
      return html.slice(0, end) + script + html.slice(end);
    }
  }

  return script + html;
}

/** A start tag with its attributes. */
const START_TAG = new RegExp(`<([a-zA-Z][\\w:-]*)${ATTRIBUTES}`, 'g');

/** One attribute of an {@link ATTRIBUTES} capture, in order. */
const ATTRIBUTE = new RegExp(String.raw`\s+([^\s"'>/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>` + '`' + String.raw`]+)))?`, 'g');

/**
 * Attributes of a start tag (names lower-cased; the first occurrence wins, as in HTML).
 *
 * @returns {Map<string, string>}
 */
export function attributesOf(text) {
  const attributes = new Map();
  for (const match of text.matchAll(ATTRIBUTE)) {
    const name = match[1].toLowerCase();
    if (!attributes.has(name)) {
      attributes.set(name, match[2] ?? match[3] ?? match[4] ?? '');
    }
  }

  return attributes;
}

/**
 * Attributes of the composition root: the first element with `data-composition-id`, outside comments, `<script>`
 * and `<style>`; null when there is none.
 *
 * @returns {Map<string, string>|null}
 */
export function compositionRootAttributes(html) {
  const visible = html
    .replace(/<!--[\s\S]*?(?:-->|$)/g, '')
    .replace(/<(script|style)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)/gi, '');
  for (const match of visible.matchAll(START_TAG)) {
    const attributes = attributesOf(match[2] ?? '');
    if (attributes.has('data-composition-id')) {
      return attributes;
    }
  }

  return null;
}

/** `data-composition-id` of the composition root (the template key of a scene folder), or null. */
export function compositionIdOf(html) {
  return compositionRootAttributes(html)?.get('data-composition-id') ?? null;
}

/**
 * `data-duration` (seconds) of the composition root: the first element with `data-composition-id`, outside
 * comments, `<script>` and `<style>`. Null when there is no root, no `data-duration`, or it is not a positive
 * finite number.
 */
export function compositionDurationSeconds(html) {
  const attributes = compositionRootAttributes(html);
  if (!attributes) {
    return null;
  }
  const raw = attributes.get('data-duration');
  const seconds = raw === undefined || raw.trim() === '' ? Number.NaN : Number(raw);

  return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
}

/**
 * Frames HyperFrames renders for a root `data-duration` at `fps`: `ceil(seconds × fps)`, with the tolerance it
 * applies to float error (README "Frames": 50.00001 → 50 frames, 50.004 → 51).
 */
export function framesForDuration(seconds, fps) {
  return Math.max(1, Math.ceil(seconds * fps - 1e-4));
}

async function mirror(source, target, skip = new Set(), relative = '') {
  await mkdir(target, { recursive: true });
  for (const entry of await readdir(source, { withFileTypes: true })) {
    const name = relative === '' ? entry.name : `${relative}/${entry.name}`;
    if (skip.has(name)) {
      continue;
    }
    const from = path.join(source, entry.name);
    const to = path.join(target, entry.name);
    if (entry.isDirectory()) {
      await mirror(from, to, skip, name);
    } else if (entry.isFile()) {
      // Hard links: same volume, no data copied; removing the staged copy leaves the originals alone.
      await link(from, to).catch(() => copyFile(from, to));
    }
    // Symlinks are left out of the staged copy.
  }
}

/**
 * Copies a folder with hard links (a regular copy across volumes), leaving out symlinks and the given relative
 * POSIX paths (files or folders). A file of the copy must be replaced (removed, then written), never written in
 * place: it shares its data with the original.
 *
 * @param {string} source
 * @param {string} target created when missing
 * @param {{skip?: string[]}} [options]
 */
export async function mirrorFolder(source, target, { skip = [] } = {}) {
  await mirror(source, target, new Set(skip));
}

/**
 * `hyperframes snapshot` has no `--variables`. To apply them, the composition folder is mirrored (hard links)
 * into `<stagingRoot>/<uuid>/` with the variables script injected into `index.html`. The caller runs the
 * snapshot there and then calls `cleanup()`, which removes only that staged folder.
 *
 * @returns {Promise<{dir: string, cleanup: () => Promise<void>}>}
 */
export async function stageWithVariables(compositionDir, stagingRoot, variables) {
  const dir = path.join(stagingRoot, randomUUID());
  const cleanup = () => rm(dir, { recursive: true, force: true });
  try {
    await mirror(compositionDir, dir);
    const index = path.join(dir, 'index.html');
    const html = await readFile(index, 'utf8');
    // Replace the hard link with a new file, so the original index.html is not changed.
    await rm(index);
    await writeFile(index, injectVariables(html, variables));
  } catch (error) {
    await cleanup();
    throw error;
  }

  return { dir, cleanup };
}
