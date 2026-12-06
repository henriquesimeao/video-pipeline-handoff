import { createHash } from 'node:crypto';
import { copyFile, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';

/**
 * Browser libraries the service writes into composition folders under `_vendor/` (T22b dotLottie, T24b three.js; GSAP
 * is handled apart in lib/composition.mjs). Their files come from the npm package installed by `npm ci` and are checked against
 * `renderer/vendor.lock.json` at image build ({@link installVendorPackage}, run by bin/install-vendor.mjs), which
 * copies them to `/opt/renderer-vendor/<dest>/` with a `manifest.json` (name, version, sha256 of each file).
 * At runtime the service trusts a vendor folder only when every file of its manifest is there with that sha256
 * ({@link vendorVersion}).
 */

export const MANIFEST = 'manifest.json';
/** Name of the dotLottie folder, under `/opt/renderer-vendor/` and under a composition's `_vendor/`. */
export const DOTLOTTIE_DEST = 'dotlottie';
/** Files of `_vendor/dotlottie/` in a composition (the page imports `index.js`, which loads the `.wasm`). */
export const DOTLOTTIE_FILES = ['index.js', 'dotlottie-player.wasm', 'LICENSE'];
/** Name of the three.js folder, under `/opt/renderer-vendor/` and under a composition's `_vendor/` (T24b). */
export const THREE_DEST = 'three';
/** Files of `_vendor/three/` in a generated_animation composition (`three.module.js` imports `./three.core.js`). */
export const THREE_FILES = ['three.module.js', 'three.core.js', 'LICENSE'];
/** How long a missing or broken vendor folder is remembered before it is read again. */
export const MISSING_VENDOR_CACHE_MS = 60_000;

const SAFE_NAME = /^[A-Za-z0-9][A-Za-z0-9._-]*$/;
const SAFE_SOURCE = /^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/;

export async function sha256File(file) {
  return createHash('sha256').update(await readFile(file)).digest('hex');
}

/**
 * Packages of a vendor lock file, checked: names, versions, file names and sources that cannot leave their folders.
 *
 * @returns {Promise<Array<{name: string, version: string, dest: string, files: Array<{src: string, name: string, sha256: string}>}>>}
 */
export async function readVendorLock(file) {
  const lock = JSON.parse(await readFile(file, 'utf8'));
  if (!Array.isArray(lock?.packages) || lock.packages.length === 0) {
    throw new Error(`${file}: "packages" must be a non-empty list`);
  }
  for (const entry of lock.packages) {
    const files = Array.isArray(entry?.files) ? entry.files : [];
    const ok = typeof entry?.name === 'string' && /^(@[a-z0-9._-]+\/)?[a-z0-9._-]+$/.test(entry.name)
      && typeof entry.version === 'string' && /^\d+\.\d+\.\d+$/.test(entry.version)
      && typeof entry.dest === 'string' && SAFE_NAME.test(entry.dest)
      && files.length > 0
      && files.every((item) => typeof item?.src === 'string' && SAFE_SOURCE.test(item.src) && !item.src.split('/').includes('..')
        && typeof item.name === 'string' && SAFE_NAME.test(item.name) && item.name !== MANIFEST
        && typeof item.sha256 === 'string' && /^[0-9a-f]{64}$/.test(item.sha256));
    if (!ok) {
      throw new Error(`${file}: invalid package entry ${JSON.stringify(entry?.name ?? entry)}`);
    }
  }

  return lock.packages;
}

/**
 * Image build step: checks that `<modulesDir>/node_modules/<name>` is the locked version and that every locked file
 * has its sha256, then writes them to `<vendorRoot>/<dest>/` (replacing the folder) with a `manifest.json`.
 * Throws (and writes nothing) on any difference.
 *
 * @returns {Promise<string>} the folder written
 */
export async function installVendorPackage(entry, { modulesDir, vendorRoot }) {
  const packageDir = path.join(modulesDir, 'node_modules', ...entry.name.split('/'));
  const installed = JSON.parse(await readFile(path.join(packageDir, 'package.json'), 'utf8')).version;
  if (installed !== entry.version) {
    throw new Error(`${entry.name}: installed ${installed}, locked ${entry.version} (update renderer/vendor.lock.json together with package.json)`);
  }
  for (const item of entry.files) {
    const actual = await sha256File(path.join(packageDir, item.src));
    if (actual !== item.sha256) {
      throw new Error(`${entry.name}@${entry.version} ${item.src}: sha256 ${actual}, locked ${item.sha256}`);
    }
  }
  const target = path.join(vendorRoot, entry.dest);
  await rm(target, { recursive: true, force: true });
  await mkdir(target, { recursive: true });
  for (const item of entry.files) {
    await copyFile(path.join(packageDir, item.src), path.join(target, item.name));
  }
  const manifest = { name: entry.name, version: entry.version, files: Object.fromEntries(entry.files.map((item) => [item.name, item.sha256])) };
  await writeFile(path.join(target, MANIFEST), `${JSON.stringify(manifest, null, 2)}\n`);

  return target;
}

/**
 * Version of the package in a vendor folder (`/opt/renderer-vendor/<dest>/`), or null when the folder, its
 * manifest or any file listed there is missing, or a file's sha256 differs from the manifest.
 *
 * @param {string|null|undefined} dir
 * @param {string[]} [required] file names that must be listed in the manifest
 */
export async function readVendorVersion(dir, required = []) {
  if (!dir) {
    return null;
  }
  try {
    const manifest = JSON.parse(await readFile(path.join(dir, MANIFEST), 'utf8'));
    const files = manifest?.files && typeof manifest.files === 'object' ? manifest.files : {};
    if (typeof manifest?.version !== 'string' || required.some((name) => typeof files[name] !== 'string')) {
      return null;
    }
    for (const [name, sha256] of Object.entries(files)) {
      if (!SAFE_NAME.test(name) || await sha256File(path.join(dir, name)) !== sha256) {
        return null;
      }
    }

    return manifest.version;
  } catch {
    return null;
  }
}

/**
 * {@link readVendorVersion} remembered per folder: for good once found, {@link MISSING_VENDOR_CACHE_MS} when null
 * (the image does not change while the service runs; hashing the 1.8 MB of dotLottie on every `/health` would).
 */
export class VendorVersions {
  constructor({ now = Date.now } = {}) {
    this.now = now;
    this.cache = new Map();
  }

  async get(dir, required = []) {
    const key = `${dir ?? ''}\0${required.join(',')}`;
    const cached = this.cache.get(key);
    if (cached && (cached.version !== null || this.now() < cached.expiresAt)) {
      return cached.version;
    }
    const version = await readVendorVersion(dir, required);
    this.cache.set(key, { version, expiresAt: this.now() + MISSING_VENDOR_CACHE_MS });

    return version;
  }
}
