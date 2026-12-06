import { createHash } from 'node:crypto';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';

/** Manifest written next to the bundle at image build; not part of the bundle hash. */
export const BUNDLE_MANIFEST = 'bundle.json';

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
