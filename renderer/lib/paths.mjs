import { lstat, mkdir, realpath, stat } from 'node:fs/promises';
import path from 'node:path';
import { invalid } from './errors.mjs';

/**
 * Every path in a request is relative to MEDIA_ROOT. A path is refused when it is not a non-empty string,
 * is absolute (`/x`, `C:\x`, `\\x`), contains a NUL byte or a backslash, has a `..` segment, or resolves
 * (through a symlink anywhere along it) to a place outside MEDIA_ROOT.
 */

const MAX_PATH_LENGTH = 1024;

/**
 * True when `candidate` is `root` or inside it (both already real, absolute paths).
 */
export function isInside(root, candidate) {
  return candidate === root || candidate.startsWith(root.endsWith(path.sep) ? root : root + path.sep);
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
  const normalised = path.posix.normalize(value).replace(/\/+$/, '');
  if (normalised === '' || normalised === '.') {
    throw invalid('invalid_path', `${field} must name a file or folder below MEDIA_ROOT`);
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

export class MediaPaths {
  /**
   * @param {string} realRoot real path of MEDIA_ROOT (see {@link MediaPaths.create})
   */
  constructor(realRoot) {
    this.root = realRoot;
  }

  static async create(mediaRoot) {
    const real = await realpath(mediaRoot);
    const info = await stat(real);
    if (!info.isDirectory()) {
      throw new Error(`MEDIA_ROOT is not a directory: ${mediaRoot}`);
    }

    return new MediaPaths(real);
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
    if (!isInside(this.root, real)) {
      throw invalid('path_escape', `${field} points outside MEDIA_ROOT`);
    }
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

    const ancestor = await deepestExisting(absolute);
    if (!isInside(this.root, ancestor)) {
      throw invalid('path_escape', `${field} points outside MEDIA_ROOT`);
    }

    const info = await lstat(absolute).catch((error) => {
      if (error.code === 'ENOENT') {
        return null;
      }
      throw error;
    });
    if (info?.isSymbolicLink()) {
      throw invalid('path_escape', `${field} must not be a symlink`);
    }
    if (info && (directory ? !info.isDirectory() : !info.isFile())) {
      throw invalid('invalid_path', `${field} exists and is not a ${directory ? 'directory' : 'file'}`);
    }

    await mkdir(directory ? absolute : path.dirname(absolute), { recursive: true });
    const parent = await realpath(path.dirname(absolute));
    if (!isInside(this.root, parent)) {
      throw invalid('path_escape', `${field} points outside MEDIA_ROOT`);
    }

    return path.join(parent, path.basename(absolute));
  }

  /**
   * Path relative to the root, as answered to clients (never the absolute path).
   */
  relative(absolute) {
    return path.relative(this.root, absolute).split(path.sep).join('/');
  }
}
