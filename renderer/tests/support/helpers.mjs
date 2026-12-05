import { cp, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createService } from '../../lib/service.mjs';

export const RENDERER_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
export const FAKE_TOOLS = path.join(RENDERER_ROOT, 'tests', 'support', 'fake-tools.mjs');
export const SPAWN_GRANDCHILD = path.join(RENDERER_ROOT, 'tests', 'support', 'spawn-grandchild.mjs');
export const TOKEN = 'test-token-0123456789abcdef';

export function fakeCommand(tool) {
  return [process.execPath, FAKE_TOOLS, tool];
}

/**
 * A temporary MEDIA_ROOT with the smoke fixture at `compositions/smoke` and a fake GSAP file.
 */
export async function makeMediaRoot() {
  const base = await mkdtemp(path.join(tmpdir(), 'renderer-test-'));
  const mediaRoot = path.join(base, 'media');
  await mkdir(mediaRoot, { recursive: true });
  await cp(path.join(RENDERER_ROOT, 'fixtures', 'smoke'), path.join(mediaRoot, 'compositions', 'smoke'), { recursive: true });
  const gsapFile = path.join(base, 'gsap.min.js');
  await writeFile(gsapFile, '/* fake gsap */');

  return { base, mediaRoot, gsapFile, cleanup: () => rm(base, { recursive: true, force: true }) };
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
    commands: {
      hyperframes: fakeCommand('hyperframes'),
      ffprobe: fakeCommand('ffprobe'),
      ffmpeg: fakeCommand('ffmpeg'),
      chromium: fakeCommand('chromium'),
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
