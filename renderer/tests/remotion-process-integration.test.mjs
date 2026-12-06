import assert from 'node:assert/strict';
import { copyFile, mkdir, readdir, readFile, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { REMOTION_CHILD } from '../lib/config.mjs';
import { listPids, readCmdline } from '../lib/procfs.mjs';
import { runProcess } from '../lib/process.mjs';
import { framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { makeSampleMedia } from './support/sample-media.mjs';

/**
 * Real Remotion processes (T16d M1, M2, M4, L7; renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/remotion-process-integration.test.mjs
 *
 * - a timed-out render and a shutdown during a render leave no Chrome process and no temporary file (Chrome's
 *   profile was below the job's work folder: the child runs with TMPDIR there);
 * - every socket listening while Remotion renders frames is on 127.0.0.1 / ::1, except the service's own port;
 * - the same scene rendered twice gives the same frames (framemd5);
 * - a missing media file fails a Remotion render, HyperFrames renders without it.
 *
 * Run this file alone: it checks the processes of the whole container.
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
  remotion: [process.execPath, REMOTION_CHILD],
};
const FPS = 30;
/** As long as the ids the Laravel side sends (`scene-<40 hex>-<32 hex>-a<n>`): the work folder path is as long. */
const longId = (name) => `scene-${name.padEnd(40, '0').slice(0, 40)}-${'0123456789abcdef'.repeat(2)}-a1`;
const VARIABLES = { image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl', section: 'How it works', on_screen_text: 'The brake engages', logo: 'media/logo.png' };

/** Processes (pid, command line) whose command line contains `text`, this process excluded. */
async function processesWith(text) {
  const found = [];
  for (const pid of await listPids()) {
    const cmdline = pid === process.pid ? null : await readCmdline(pid);
    if (cmdline?.includes(text)) {
      found.push({ pid, cmdline });
    }
  }

  return found;
}

/** Chrome / Remotion temporary entries of the shared temp dir. */
async function tempEntries() {
  return (await readdir(tmpdir())).filter((name) => /^(puppeteer_dev_chrome_profile-|remotion-|\.org\.chromium|\.com\.google)/.test(name)).sort();
}

/** LISTEN sockets of the container (`/proc/net/tcp`, `/proc/net/tcp6`) as `address:port`. */
async function listeningSockets() {
  const decode4 = (hex) => [6, 4, 2, 0].map((index) => parseInt(hex.slice(index, index + 2), 16)).join('.');
  const decode6 = (hex) => {
    const bytes = [];
    for (let word = 0; word < 4; word += 1) {
      const chunk = hex.slice(word * 8, word * 8 + 8);
      bytes.push(...[6, 4, 2, 0].map((index) => chunk.slice(index, index + 2)));
    }
    const groups = [];
    for (let index = 0; index < 16; index += 2) {
      groups.push(parseInt(bytes[index] + bytes[index + 1], 16).toString(16));
    }
    const text = groups.join(':');
    if (text === '0:0:0:0:0:0:0:1') {
      return '::1';
    }
    if (text === '0:0:0:0:0:0:0:0') {
      return '::';
    }
    if (text.startsWith('0:0:0:0:0:ffff:')) {
      return `::ffff:${decode4([bytes[12], bytes[13], bytes[14], bytes[15]].reverse().join(''))}`;
    }
    return text;
  };
  const sockets = [];
  for (const [file, decode] of [['/proc/net/tcp', decode4], ['/proc/net/tcp6', decode6]]) {
    const lines = (await readFile(file, 'utf8').catch(() => '')).trim().split('\n').slice(1);
    for (const line of lines) {
      const [, local, , state] = line.trim().split(/\s+/);
      if (state === '0A') {
        const [address, port] = local.split(':');
        sockets.push({ address: decode(address), port: parseInt(port, 16) });
      }
    }
  }

  return sockets;
}

const isLoopback = (address) => /^127\./.test(address) || address === '::1' || /^::ffff:127\./.test(address);

describe('real Remotion processes', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let sample;
  let tempBefore;

  const start = async (overrides = {}) => {
    api = await startService(media, {
      commands: realCommands,
      gsapFile: process.env.GSAP_FILE,
      remotionBundleDir: process.env.REMOTION_BUNDLE_DIR,
      renderTimeoutMs: 600_000,
      ...overrides,
    });
  };

  before(async () => {
    media = await makeMediaRoot();
    sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample'));
    tempBefore = await tempEntries();
    await start();
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  async function remotionBody(id, key, frames, { image = true } = {}) {
    const dir = `rscenes/${id}`;
    await mkdir(path.join(media.mediaRoot, dir, 'media'), { recursive: true });
    if (image) {
      await copyFile(key === 'labeled_diagram' ? sample.diagram : sample.photo, path.join(media.mediaRoot, dir, 'media', 'image.jpg'));
    }
    await copyFile(sample.logo, path.join(media.mediaRoot, dir, 'media', 'logo.png'));

    return { id, engine: 'remotion', template: key, composition_dir: dir, output: `renders/${id}/scene.mp4`, fps: FPS, frames, variables: { ...VARIABLES, duration_s: Number(framesToSeconds(frames, FPS)) } };
  }

  const status = async (id) => (await api.request('GET', `/renders/${id}`)).body;
  const finished = (id, timeoutMs = 300_000) => waitFor(async () => {
    const body = await status(id);
    return ['done', 'failed'].includes(body.status) ? body : null;
  }, timeoutMs);
  const workDir = (id) => path.join(media.mediaRoot, 'renders', '.service', id, 'work');

  /** Waits until Chrome runs for the job (its command line names the work folder) and frames are being rendered. */
  async function rendering(id) {
    return waitFor(async () => {
      const chrome = (await processesWith(`${workDir(id)}/`)).filter((proc) => /headless|chrome/i.test(proc.cmdline));
      return chrome.length > 0 && (await status(id)).progress > 0 ? chrome : null;
    }, 120_000);
  }

  async function assertNothingLeft(t, id) {
    await waitFor(async () => (await processesWith(`${workDir(id)}/`)).length === 0, 5000).catch(() => null);
    assert.deepEqual((await processesWith(`${workDir(id)}/`)).map((proc) => proc.cmdline.slice(0, 160)), [], 'no process of the job is left');
    assert.deepEqual((await processesWith('headless_shell')).concat(await processesWith('chrome-headless-shell')).map((proc) => proc.cmdline.slice(0, 160)), [], 'no Chrome is left in the container');
    await assert.rejects(stat(workDir(id)), 'the work folder (Chrome profile, temporary files) is gone');
    assert.deepEqual(await tempEntries(), tempBefore, `nothing new in ${tmpdir()}`);
    t.diagnostic(`${id}: no process, no work folder, ${tmpdir()} unchanged (${tempBefore.length} matching entries before and after)`);
  }

  it('Chrome runs with its profile below the job work folder (TMPDIR); every listening socket while rendering is loopback', { timeout: 300_000 }, async (t) => {
    const id = longId('sockets');
    const submitted = await api.request('POST', '/renders', { body: await remotionBody(id, 'labeled_diagram', 240) });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const chrome = await rendering(id);
    const profile = chrome.map((proc) => /--user-data-dir=(\S+)/.exec(proc.cmdline)?.[1]).find(Boolean);
    t.diagnostic(`Chrome for ${id} (work folder ${workDir(id).length} chars): ${chrome.length} process(es), --user-data-dir=${profile}`);
    assert.ok(profile?.startsWith(`${workDir(id)}/`), 'Chrome profile below the work folder');

    const seen = new Map();
    let samples = 0;
    while ((await status(id)).status === 'running') {
      for (const socket of await listeningSockets()) {
        seen.set(`${socket.address}:${socket.port}`, socket);
      }
      samples += 1;
      await new Promise((resolve) => setTimeout(resolve, 200));
    }
    const done = await finished(id);
    assert.equal(done.status, 'done', JSON.stringify(done));
    const others = [...seen.values()].filter((socket) => socket.port !== api.port);
    t.diagnostic(`listening while rendering (${samples} samples): ${[...seen.keys()].sort().join(', ')}; service port ${api.port}`);
    assert.ok(others.length > 0, 'Remotion and Chrome listen while rendering (the check saw them)');
    for (const socket of others) {
      assert.ok(isLoopback(socket.address), `${socket.address}:${socket.port} listens on a non-loopback address`);
    }
    await assertNothingLeft(t, id);
  });

  it('a render that times out: failed, no Chrome process, no temporary files', { timeout: 300_000 }, async (t) => {
    await api.close();
    await start({ renderTimeoutMs: 15_000 });
    const id = longId('timeout');
    assert.equal((await api.request('POST', '/renders', { body: await remotionBody(id, 'timeline', 900) })).status, 202);
    const chrome = await rendering(id);
    t.diagnostic(`Chrome running before the timeout: pids ${chrome.map((proc) => proc.pid).join(', ')}`);
    const failed = await finished(id, 120_000);
    assert.equal(failed.status, 'failed');
    assert.match(failed.error, /timed out/);
    await assertNothingLeft(t, id);
    await api.close();
    await start();
  });

  it('a shutdown during a render: interrupted, no Chrome process, no temporary files', { timeout: 300_000 }, async (t) => {
    const id = longId('shutdown');
    assert.equal((await api.request('POST', '/renders', { body: await remotionBody(id, 'narrator_card', 900) })).status, 202);
    const chrome = await rendering(id);
    t.diagnostic(`Chrome running before the shutdown: pids ${chrome.map((proc) => proc.pid).join(', ')}`);
    const started = Date.now();
    await api.close();
    t.diagnostic(`shutdown took ${Date.now() - started} ms`);
    const persisted = JSON.parse(await readFile(path.join(media.mediaRoot, 'renders', '.service', id, 'status.json'), 'utf8'));
    assert.deepEqual([persisted.status, persisted.error_code], ['failed', 'interrupted']);
    await assertNothingLeft(t, id);
    await start();
  });

  it('is deterministic: the same scene rendered twice has the same frames (framemd5)', { timeout: 300_000 }, async (t) => {
    const sums = [];
    for (const name of ['determinism-a', 'determinism-b']) {
      const id = longId(name);
      assert.equal((await api.request('POST', '/renders', { body: await remotionBody(id, 'labeled_diagram', 60) })).status, 202);
      const done = await finished(id);
      assert.equal(done.status, 'done', JSON.stringify(done));
      const result = await runProcess(['ffmpeg'], ['-v', 'error', '-i', path.join(media.mediaRoot, done.output), '-f', 'framemd5', '-'], { timeoutMs: 120_000 });
      assert.equal(result.code, 0, result.tail.join(' | '));
      sums.push(result.stdout.split('\n').filter((line) => line !== '' && !line.startsWith('#')));
    }
    assert.equal(sums[0].length, 60);
    assert.deepEqual(sums[1], sums[0]);
    t.diagnostic(`60 frames, identical framemd5 (first ${sums[0][0].split(',').at(-1).trim()}, last ${sums[0].at(-1).split(',').at(-1).trim()})`);
  });

  it('a missing media file fails a Remotion render; HyperFrames renders the same scene without it (L7)', { timeout: 300_000 }, async (t) => {
    const id = longId('missing-media');
    assert.equal((await api.request('POST', '/renders', { body: await remotionBody(id, 'image_motion', 60, { image: false }) })).status, 202);
    const failed = await finished(id);
    assert.equal(failed.status, 'failed', JSON.stringify(failed));
    t.diagnostic(`Remotion without media/image.jpg: ${failed.error}`);
    await assertNothingLeft(t, id);

    const hfId = 'hf-missing-media';
    await stageTemplate({ key: 'image_motion', targetDir: path.join(media.mediaRoot, 'hscenes', hfId), durationS: 2, media: { 'logo.png': sample.logo } });
    const submitted = await api.request('POST', '/renders', { body: { id: hfId, composition_dir: `hscenes/${hfId}`, output: `renders/${hfId}/scene.mp4`, variables: { ...VARIABLES, duration_s: 2 } } });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished(hfId);
    assert.equal(done.status, 'done', JSON.stringify(done));
    t.diagnostic(`HyperFrames without media/image.jpg: ${done.status}, ${done.size_bytes} bytes`);
  });
});
