import { lstat, mkdir, readdir, realpath, stat } from 'node:fs/promises';
import path from 'node:path';
import { HttpError, invalid } from './errors.mjs';

/**
 * Every path in a request is relative to MEDIA_ROOT. A path is refused when it is not a non-empty string,
 * is absolute (`/x`, `C:\x`, `\\x`), contains a NUL byte or a backslash, has a `..` segment or a segment
 * starting with `-` (it could be read as a CLI option), points into a folder reserved for the service
 * ({@link RESERVED_DIRS}), or resolves (through a symlink anywhere along it) to a place outside MEDIA_ROOT
 * or inside a reserved folder.
 */

const MAX_PATH_LENGTH = 1024;
/** Most entries {@link assertNoSymlinks} walks in a composition folder. */
export const MAX_COMPOSITION_ENTRIES = 20_000;

/** Service state (`.service/<id>/`: status, variables, work dir) and snapshot staging; never in a request. */
export const SERVICE_DIR = 'renders/.service';
export const STAGING_DIR = 'renders/.staging';
export const RESERVED_DIRS = [SERVICE_DIR, STAGING_DIR];

/**
 * True when `candidate` is `root` or inside it (both already real, absolute paths).
 */
export function isInside(root, candidate) {
  return candidate === root || candidate.startsWith(root.endsWith(path.sep) ? root : root + path.sep);
}

function reservedError(field) {
  return invalid('path_escape', `${field} must not point into a folder reserved for the render service`);
}

/**
 * Lexical check and normalisation of a relative path. Returns the normalised POSIX form (no `.` segments,
 * no trailing slash).
 *
 * @param {unknown} value
 * @param {string} field name used in the error message
 */
export function normaliseRelative(value, field) {
  if (typeof value !== 'string' || value.trim() === '') {
    throw invalid('invalid_path', `${field} must be a non-empty relative path`);
  }
  if (value.length > MAX_PATH_LENGTH) {
    throw invalid('invalid_path', `${field} is too long`);
  }
  if (value.includes('\0') || value.includes('\\')) {
    throw invalid('invalid_path', `${field} must not contain NUL or backslash characters`);
  }
  if (path.posix.isAbsolute(value) || /^[A-Za-z]:/.test(value)) {
    throw invalid('path_escape', `${field} must be relative to MEDIA_ROOT`);
  }
  const segments = value.split('/');
  if (segments.includes('..')) {
    throw invalid('path_escape', `${field} must not contain '..'`);
  }
  if (segments.some((segment) => segment.startsWith('-'))) {
    throw invalid('invalid_path', `${field} must not have a path segment starting with '-'`);
  }
  const normalised = path.posix.normalize(value).replace(/\/+$/, '');
  if (normalised === '' || normalised === '.') {
    throw invalid('invalid_path', `${field} must name a file or folder below MEDIA_ROOT`);
  }
  if (RESERVED_DIRS.some((dir) => normalised === dir || normalised.startsWith(`${dir}/`))) {
    throw reservedError(field);
  }

  return normalised;
}

/**
 * Real path of the deepest existing ancestor of `absolute` (itself when it exists).
 */
async function deepestExisting(absolute) {
  let current = absolute;
  for (;;) {
    try {
      return await realpath(current);
    } catch (error) {
      if (error.code !== 'ENOENT' && error.code !== 'ENOTDIR') {
        throw error;
      }
      const parent = path.dirname(current);
      if (parent === current) {
        throw error;
      }
      current = parent;
    }
  }
}

/**
 * Refuses a folder that contains a symlink anywhere below it (lstat walk, symlinks are never followed), or more
 * than {@link MAX_COMPOSITION_ENTRIES} entries. HyperFrames and Chrome read every file of a composition, so a
 * link could make them read (or a template embed) a file outside MEDIA_ROOT.
 *
 * @param {string} dir absolute, real path
 * @param {string} field name used in the error message
 */
export async function assertNoSymlinks(dir, field) {
  const pending = [dir];
  let seen = 0;
  while (pending.length > 0) {
    const current = pending.pop();
    for (const entry of await readdir(current, { withFileTypes: true })) {
      seen += 1;
      if (seen > MAX_COMPOSITION_ENTRIES) {
        throw invalid('too_many_files', `${field} has more than ${MAX_COMPOSITION_ENTRIES} entries`);
      }
      const absolute = path.join(current, entry.name);
      if (entry.isSymbolicLink()) {
        throw invalid('path_escape', `${field} must not contain symlinks (found ${path.relative(dir, absolute).split(path.sep).join('/')})`);
      }
      if (entry.isDirectory()) {
        pending.push(absolute);
      }
    }
  }
}

/**
 * Throws when `absolute` exists and is a symlink (a write would go wherever it points).
 */
export async function assertNotSymlink(absolute, label) {
  const info = await lstat(absolute).catch((error) => (error.code === 'ENOENT' ? null : Promise.reject(error)));
  if (info?.isSymbolicLink()) {
    throw new HttpError(422, 'path_escape', `${label} must not be a symlink`);
  }

  return info;
}

export class MediaPaths {
  /**
   * @param {string} realRoot real path of MEDIA_ROOT (see {@link MediaPaths.create})
   * @param {string[]} reservedReal real paths of the reserved folders
   */
  constructor(realRoot, reservedReal = []) {
    this.root = realRoot;
    this.reserved = reservedReal;
  }

  /**
   * Resolves MEDIA_ROOT and creates the reserved folders (so their real paths are known).
   */
  static async create(mediaRoot) {
    const real = await realpath(mediaRoot);
    const info = await stat(real);
    if (!info.isDirectory()) {
      throw new Error(`MEDIA_ROOT is not a directory: ${mediaRoot}`);
    }
    const reserved = [];
    for (const dir of RESERVED_DIRS) {
      const absolute = path.join(real, dir);
      await mkdir(absolute, { recursive: true });
      const resolved = await realpath(absolute);
      if (!isInside(real, resolved)) {
        throw new Error(`${dir} points outside MEDIA_ROOT`);
      }
      reserved.push(resolved);
    }

    return new MediaPaths(real, reserved);
  }

  /** Absolute path of a reserved folder below the root (`SERVICE_DIR` or `STAGING_DIR`). */
  reservedPath(dir) {
    return this.reserved[RESERVED_DIRS.indexOf(dir)] ?? path.join(this.root, dir);
  }

  /**
   * Refuses a real path outside the root or inside a reserved folder.
   */
  assertAllowed(real, field) {
    if (!isInside(this.root, real)) {
      throw invalid('path_escape', `${field} points outside MEDIA_ROOT`);
    }
    if (this.reserved.some((dir) => isInside(dir, real))) {
      throw reservedError(field);
    }
  }

  /**
   * Absolute path of an existing entry, after following symlinks, refused when outside the root.
   *
   * @param {unknown} relative
   * @param {string} field
   * @param {'file'|'directory'} type
   */
  async existing(relative, field, type) {
    const normalised = normaliseRelative(relative, field);
    let real;
    try {
      real = await realpath(path.join(this.root, normalised));
    } catch (error) {
      if (error.code === 'ENOENT' || error.code === 'ENOTDIR') {
        throw invalid('not_found', `${field} does not exist: ${normalised}`);
      }
      throw error;
    }
    this.assertAllowed(real, field);
    const info = await stat(real);
    if (type === 'directory' ? !info.isDirectory() : !info.isFile()) {
      throw invalid('not_found', `${field} is not a ${type}: ${normalised}`);
    }

    return real;
  }

  /**
   * Absolute path for a file or folder about to be written. The existing part of the path must stay inside
   * the root after following symlinks, the target itself must not be a symlink; missing parent folders are
   * created (they are new, so they cannot be symlinks).
   *
   * @param {unknown} relative
   * @param {string} field
   * @param {{directory?: boolean}} options `directory: true` creates the target folder itself too
   */
  async writable(relative, field, { directory = false } = {}) {
    const normalised = normaliseRelative(relative, field);
    const absolute = path.join(this.root, normalised);

    this.assertAllowed(await deepestExisting(absolute), field);

    const info = await assertNotSymlink(absolute, field);
    if (info && (directory ? !info.isDirectory() : !info.isFile())) {
      throw invalid('invalid_path', `${field} exists and is not a ${directory ? 'directory' : 'file'}`);
    }

    await mkdir(directory ? absolute : path.dirname(absolute), { recursive: true });
    const parent = await realpath(path.dirname(absolute));
    this.assertAllowed(parent, field);
    const target = path.join(parent, path.basename(absolute));
    if (directory) {
      this.assertAllowed(await realpath(target), field);
    }

    return target;
  }

  /**
   * Absolute path of an existing regular file reached without any symlink: every segment from MEDIA_ROOT down is
   * checked with `lstat` (nothing is followed), so the answer is the file itself, inside MEDIA_ROOT and outside the
   * reserved folders (T18b `POST /probe`).
   *
   * @throws {HttpError} 404 `not_found` when it does not exist; 422 `path_escape` for a symlink anywhere along the
   *   path; 422 `invalid_path` when it is not a regular file
   */
  async fileWithoutSymlinks(relative, field) {
    const normalised = normaliseRelative(relative, field);
    const segments = normalised.split('/');
    let current = this.root;
    for (const [index, segment] of segments.entries()) {
      current = path.join(current, segment);
      const info = await lstat(current).catch((error) => (['ENOENT', 'ENOTDIR'].includes(error.code) ? null : Promise.reject(error)));
      if (info === null || (index < segments.length - 1 && !info.isDirectory() && !info.isSymbolicLink())) {
        throw new HttpError(404, 'not_found', `${field} does not exist: ${normalised}`);
      }
      if (info.isSymbolicLink()) {
        throw invalid('path_escape', `${field} must not be or go through a symlink`);
      }
      if (index === segments.length - 1 && !info.isFile()) {
        throw invalid('invalid_path', `${field} is not a file: ${normalised}`);
      }
    }
    this.assertAllowed(await realpath(current), field);

    return current;
  }

  /**
   * Path relative to the root, as answered to clients (never the absolute path).
   */
  relative(absolute) {
    return path.relative(this.root, absolute).split(path.sep).join('/');
  }
}
