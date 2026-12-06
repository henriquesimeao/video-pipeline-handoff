import { createHash } from 'node:crypto';
import { cp, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createService } from '../../lib/service.mjs';

export const RENDERER_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
export const FAKE_TOOLS = path.join(RENDERER_ROOT, 'tests', 'support', 'fake-tools.mjs');
export const SPAWN_GRANDCHILD = path.join(RENDERER_ROOT, 'tests', 'support', 'spawn-grandchild.mjs');
export const TOKEN = 'test-token-0123456789abcdef';
/** Content of the fake Remotion bundle made by {@link makeMediaRoot} (`bundle.json` is not part of the hash). */
export const FAKE_BUNDLE_FILES = { 'index.html': '<!doctype html>', 'bundle.js': 'console.log(1)' };
/**
 * Expected `remotion_bundle` of that fake bundle, written out by hand from the definition in
 * remotion/bundle-hash.mjs: sha256 over `<path>\0<bytes>\0` per file, sorted by path.
 */
export const FAKE_BUNDLE_SHA = createHash('sha256').update('bundle.js\0console.log(1)\0index.html\0<!doctype html>\0').digest('hex');
/** Version in the fake dotLottie vendor folder made by {@link makeMediaRoot} (lib/vendor.mjs manifest). */
export const FAKE_DOTLOTTIE_VERSION = '0.83.2';
/** Content of the fake dotLottie files (not runnable: for the fake HyperFrames only). */
export const FAKE_DOTLOTTIE_FILES = { 'index.js': 'export class DotLottie {}', 'dotlottie-player.wasm': '\0asm fake', LICENSE: 'MIT (fake)' };
/** Version in the fake three.js vendor folder made by {@link makeMediaRoot}. */
export const FAKE_THREE_VERSION = '0.187.0';
/** Content of the fake three.js files (not runnable: for the fake HyperFrames only). */
export const FAKE_THREE_FILES = { 'three.module.js': "export * from './three.core.js';", 'three.core.js': 'export const REVISION = "187";', LICENSE: 'MIT (fake three)' };

/**
 * A three.js vendor folder like the image's `/opt/renderer-vendor/three/` (lib/vendor.mjs manifest).
 */
export function makeThreeDir(dir, files = FAKE_THREE_FILES, version = FAKE_THREE_VERSION) {
  return makeDotlottieDir(dir, files, version, 'three');
}

/**
 * A dotLottie vendor folder like the image's `/opt/renderer-vendor/dotlottie/`: the files and a manifest with their
 * sha256 (lib/vendor.mjs).
 */
export async function makeDotlottieDir(dir, files = FAKE_DOTLOTTIE_FILES, version = FAKE_DOTLOTTIE_VERSION, name = '@lottiefiles/dotlottie-web') {
  await mkdir(dir, { recursive: true });
  const hashes = {};
  for (const [file, content] of Object.entries(files)) {
    await writeFile(path.join(dir, file), content);
    hashes[file] = createHash('sha256').update(content).digest('hex');
  }
  await writeFile(path.join(dir, 'manifest.json'), JSON.stringify({ name, version, files: hashes }));

  return dir;
}

export function fakeCommand(tool) {
  return [process.execPath, FAKE_TOOLS, tool];
}

/**
 * A temporary MEDIA_ROOT with the smoke fixture at `compositions/smoke`, a fake GSAP file, and a fake Remotion
 * bundle folder (`index.html` + `bundle.json`) outside MEDIA_ROOT.
 */
export async function makeMediaRoot() {
  const base = await mkdtemp(path.join(tmpdir(), 'renderer-test-'));
  const mediaRoot = path.join(base, 'media');
  await mkdir(mediaRoot, { recursive: true });
  await cp(path.join(RENDERER_ROOT, 'fixtures', 'smoke'), path.join(mediaRoot, 'compositions', 'smoke'), { recursive: true });
  const gsapFile = path.join(base, 'gsap.min.js');
  await writeFile(gsapFile, '/* fake gsap */');
  const remotionBundleDir = path.join(base, 'remotion-bundle');
  await mkdir(remotionBundleDir, { recursive: true });
  for (const [name, content] of Object.entries(FAKE_BUNDLE_FILES)) {
    await writeFile(path.join(remotionBundleDir, name), content);
  }
  await writeFile(path.join(remotionBundleDir, 'bundle.json'), JSON.stringify({ remotion: '4.0.548' }));
  const dotlottieDir = await makeDotlottieDir(path.join(base, 'vendor', 'dotlottie'));
  const threeDir = await makeThreeDir(path.join(base, 'vendor', 'three'));

  return { base, mediaRoot, gsapFile, remotionBundleDir, dotlottieDir, threeDir, cleanup: () => rm(base, { recursive: true, force: true }) };
}

export function testConfig(media, overrides = {}) {
  return {
    mediaRoot: media.mediaRoot,
    token: TOKEN,
    port: 0,
    concurrency: 1,
    workers: 1,
    minFreeGb: 0,
    snapshotConcurrency: 1,
    tempDir: tmpdir(),
    renderTimeoutMs: 20_000,
    snapshotTimeoutMs: 20_000,
    requestTimeoutMs: 60_000,
    gsapFile: media.gsapFile,
    dotlottieDir: media.dotlottieDir,
    threeDir: media.threeDir,
    remotionBundleDir: media.remotionBundleDir,
    remotionConcurrency: 1,
    commands: {
      hyperframes: fakeCommand('hyperframes'),
      ffprobe: fakeCommand('ffprobe'),
      ffmpeg: fakeCommand('ffmpeg'),
      chromium: fakeCommand('chromium'),
      remotion: fakeCommand('remotion'),
    },
    ...overrides,
  };
}

/**
 * Starts the service on a random local port.
 */
export async function startService(media, overrides = {}) {
  const service = await createService(testConfig(media, overrides));
  await new Promise((resolve) => service.server.listen(0, '127.0.0.1', resolve));
  const { port } = service.server.address();
  const url = `http://127.0.0.1:${port}`;

  async function request(method, pathname, { body, token = TOKEN, raw, signal } = {}) {
    const headers = {};
    if (token !== null) {
      headers['x-renderer-token'] = token;
    }
    if (body !== undefined || raw !== undefined) {
      headers['content-type'] = 'application/json';
    }
    const response = await fetch(url + pathname, { method, headers, signal, body: raw ?? (body === undefined ? undefined : JSON.stringify(body)) });
    const text = await response.text();

    return { status: response.status, headers: response.headers, body: text ? JSON.parse(text) : null };
  }

  return { service, url, port, request, close: () => service.close() };
}

export async function waitFor(check, timeoutMs = 10_000) {
  const started = Date.now();
  for (;;) {
    const value = await check();
    if (value) {
      return value;
    }
    if (Date.now() - started > timeoutMs) {
      throw new Error('waitFor: timed out');
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
}

export async function readCalls(file) {
  try {
    return (await readFile(file, 'utf8')).trim().split('\n').filter(Boolean).map((line) => JSON.parse(line));
  } catch {
    return [];
  }
}

/** Value of a `--name=value` argument in a recorded call. */
export function argValue(args, name) {
  return args.find((arg) => arg.startsWith(`${name}=`))?.slice(name.length + 1);
}

/**
 * Whether a process still runs (a zombie counts as gone: it only waits to be reaped).
 */
export async function isAlive(pid) {
  const hasProc = await readFile('/proc/self/stat', 'utf8').then(() => true, () => false);
  if (hasProc) {
    try {
      const stat = await readFile(`/proc/${pid}/stat`, 'utf8');
      const state = stat.slice(stat.lastIndexOf(')') + 2, stat.lastIndexOf(')') + 3);
      return state !== 'Z' && state !== 'X';
    } catch {
      return false;
    }
  }
  try {
    process.kill(pid, 0);
    return true;
  } catch {
    return false;
  }
}

/** Path of a job's status file below MEDIA_ROOT. */
export function statusFile(media, id) {
  return path.join(media.mediaRoot, 'renders', '.service', id, 'status.json');
}
