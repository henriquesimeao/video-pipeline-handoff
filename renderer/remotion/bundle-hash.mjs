import { createHash } from 'node:crypto';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/** Manifest written next to the bundle at image build; not part of the bundle hash. */
export const BUNDLE_MANIFEST = 'bundle.json';

/** `renderer/` (the folder holding `remotion/`, `templates/`, `lib/`). */
export const RENDERER_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

/**
 * Files the bundle is built from, relative to the renderer folder: the React sources, the shared CSS they import,
 * and the HTML templates `remotion/templates-css.mjs` generates `src/templates.css` from.
 */
export const BUNDLE_SOURCES = [
  'remotion/src',
  'templates/hyperframes/_shared/scene.css',
  ...['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip'].map((key) => `templates/hyperframes/${key}/landscape/index.html`),
];

async function filesBelow(entry) {
  const info = await readdir(entry, { withFileTypes: true }).catch((error) => (error.code === 'ENOTDIR' ? null : Promise.reject(error)));
  if (info === null) {
    return [entry];
  }
  const nested = await Promise.all(info.filter((item) => !item.name.startsWith('.')).map((item) => filesBelow(path.join(entry, item.name))));

  return nested.flat();
}

/**
 * SHA-256 (hex) of the bundle's sources ({@link BUNDLE_SOURCES} below `root`): relative POSIX path and content of
 * each file, in sorted order, as `<path>\0<bytes>\0`. Written into `bundle.json` as `source_sha256` at build;
 * `/health` compares it with the sources mounted at runtime (`remotion_bundle_stale`).
 *
 * @param {string} [root] renderer folder (default: the one this module lives in)
 */
export async function sourceHash(root = RENDERER_ROOT) {
  const all = (await Promise.all(BUNDLE_SOURCES.map((source) => filesBelow(path.join(root, ...source.split('/')))))).flat().sort();
  const hash = createHash('sha256');
  for (const file of all) {
    hash.update(path.relative(root, file).split(path.sep).join('/'));
    hash.update('\0');
    hash.update(await readFile(file));
    hash.update('\0');
  }

  return hash.digest('hex');
}

/**
 * SHA-256 (hex) of the content of a Remotion bundle folder: every regular file below it except
 * {@link BUNDLE_MANIFEST}, in sorted order of its relative POSIX path, hashed as `<path>\0<bytes>\0`.
 * Symlinks and other non-regular entries are left out. `/health` reports it as `remotion_bundle` (the Laravel
 * side puts it in the scene input hash), so any change of what the browser loads changes it.
 *
 * @param {string} dir absolute bundle folder
 * @returns {Promise<string>}
 */
export async function bundleContentHash(dir) {
  const files = [];
  const walk = async (current) => {
    for (const entry of await readdir(current, { withFileTypes: true })) {
      const absolute = path.join(current, entry.name);
      if (entry.isDirectory()) {
        await walk(absolute);
      } else if (entry.isFile()) {
        const relative = path.relative(dir, absolute).split(path.sep).join('/');
        if (relative !== BUNDLE_MANIFEST) {
          files.push(relative);
        }
      }
    }
  };
  await walk(dir);
  files.sort();
  const hash = createHash('sha256');
  for (const relative of files) {
    hash.update(relative);
    hash.update('\0');
    hash.update(await readFile(path.join(dir, ...relative.split('/'))));
    hash.update('\0');
  }

  return hash.digest('hex');
}
