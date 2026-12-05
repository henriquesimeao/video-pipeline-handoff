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
 * Puts the variables script first: right after `<head …>`, else after `<html …>`, else at the start.
 */
export function injectVariables(html, variables) {
  const script = variablesScript(variables);
  for (const tag of [/<head(\s[^>]*)?>/i, /<html(\s[^>]*)?>/i]) {
    const match = tag.exec(html);
    if (match) {
      const end = match.index + match[0].length;
      return html.slice(0, end) + script + html.slice(end);
    }
  }

  return script + html;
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
