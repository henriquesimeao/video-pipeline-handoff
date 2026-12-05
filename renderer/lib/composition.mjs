import { randomUUID } from 'node:crypto';
import { copyFile, link, lstat, mkdir, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { HttpError } from './errors.mjs';

export const VENDOR_DIR = '_vendor';
export const GSAP_NAME = 'gsap.min.js';

/**
 * Writes the image's GSAP build to `<composition>/_vendor/gsap.min.js` (overwriting), so compositions load it
 * with `<script src="_vendor/gsap.min.js">` and never reach a CDN. Refuses a `_vendor` folder or file that
 * is a symlink (the copy would be written through it).
 */
export async function installVendor(compositionDir, gsapFile) {
  const vendorDir = path.join(compositionDir, VENDOR_DIR);
  const target = path.join(vendorDir, GSAP_NAME);

  for (const entry of [vendorDir, target]) {
    const info = await lstat(entry).catch((error) => (error.code === 'ENOENT' ? null : Promise.reject(error)));
    if (info?.isSymbolicLink()) {
      throw new HttpError(422, 'path_escape', `${VENDOR_DIR}/${entry === target ? GSAP_NAME : ''} must not be a symlink`);
    }
  }
  await mkdir(vendorDir, { recursive: true });
  await copyFile(gsapFile, target);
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
const ATTRIBUTES = String.raw`((?:\s+[^\s"'>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>` + '`' + String.raw`]+))?)*)\s*\/?>`;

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
function attributesOf(text) {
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
 * `data-duration` (seconds) of the composition root: the first element with `data-composition-id`, outside
 * comments, `<script>` and `<style>`. Null when there is no root, no `data-duration`, or it is not a positive
 * finite number.
 */
export function compositionDurationSeconds(html) {
  const visible = html
    .replace(/<!--[\s\S]*?(?:-->|$)/g, '')
    .replace(/<(script|style)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)/gi, '');
  for (const match of visible.matchAll(START_TAG)) {
    const attributes = attributesOf(match[2] ?? '');
    if (!attributes.has('data-composition-id')) {
      continue;
    }
    const raw = attributes.get('data-duration');
    const seconds = raw === undefined || raw.trim() === '' ? Number.NaN : Number(raw);

    return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
  }

  return null;
}

async function mirror(source, target) {
  await mkdir(target, { recursive: true });
  for (const entry of await readdir(source, { withFileTypes: true })) {
    const from = path.join(source, entry.name);
    const to = path.join(target, entry.name);
    if (entry.isDirectory()) {
      await mirror(from, to);
    } else if (entry.isFile()) {
      // Hard links: same volume, no data copied; removing the staged copy leaves the originals alone.
      await link(from, to).catch(() => copyFile(from, to));
    }
    // Symlinks are left out of the staged copy.
  }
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
