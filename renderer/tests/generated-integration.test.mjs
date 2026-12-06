import assert from 'node:assert/strict';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { framesToSeconds } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { countFrames } from './support/media-fixtures.mjs';
import { samplePage, stageGenerated } from './support/generated-fixtures.mjs';

/**
 * Real HyperFrames + Chrome on the two sample generated_animation pages (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/generated-integration.test.mjs
 *
 * Each page renders twice (frame-identical by `framemd5`), lints clean through `POST /lint`, and gives stills
 * through `POST /snapshots`. The guard and CSP cases are in tests/generated-guard-integration.test.mjs.
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const FPS = 30;
/** 4 s scenes: 120 frames. */
const FRAMES = 120;

async function frameMd5(file) {
  const result = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', file, '-map', '0:v:0', '-f', 'framemd5', '-'], { timeoutMs: 120_000, stdoutLimit: 16 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return result.stdout.split('\n').filter((line) => line && !line.startsWith('#')).map((line) => line.split(',').at(-1).trim());
}

async function streams(file) {
  const result = await runProcess(['ffprobe'], ['-v', 'error', '-show_entries', 'stream=codec_type,codec_name,width,height,r_frame_rate,pix_fmt', '-of', 'json', file], { timeoutMs: 60_000 });

  return JSON.parse(result.stdout).streams;
}

describe('real generated_animation pages', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  const timings = [];

  before(async () => {
    media = await makeMediaRoot();
    api = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, threeDir: process.env.THREE_DIR,
      renderTimeoutMs: 170_000, snapshotTimeoutMs: 120_000,
    });
  });

  after(async () => {
    if (timings.length > 0) {
      process.stdout.write(`# generated_animation render times: ${JSON.stringify(timings)}\n`);
    }
    await api?.close();
    await media?.cleanup();
  });

  async function stage(name, dir) {
    await stageGenerated(path.join(media.mediaRoot, dir), await samplePage(name), { durationS: Number(framesToSeconds(FRAMES, FPS)) });

    return dir;
  }

  async function render(id, dir) {
    const started = Date.now();
    const submitted = await api.request('POST', '/renders', {
      body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M', variables: { fade_in_ms: 0, fade_out_ms: 150 } },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);
    assert.equal(done.status, 'done', JSON.stringify(done));
    const seconds = (Date.now() - started) / 1000;
    timings.push({ id, video_s: FRAMES / FPS, render_s: Number(seconds.toFixed(1)), s_per_video_s: Number((seconds / (FRAMES / FPS)).toFixed(2)) });

    return path.join(media.mediaRoot, done.output);
  }

  for (const name of ['svg', 'three']) {
    it(`${name}: exact frames, 1920×1080 30 fps, no audio, frames change; two renders frame-identical`, { timeout: 360_000 }, async (t) => {
      const dir = await stage(name, `generated/${name}`);
      const first = await render(`gen-${name}-a`, dir);
      assert.equal(await countFrames(first), FRAMES, 'exact frame count');
      const info = await streams(first);
      assert.deepEqual(info.map((stream) => stream.codec_type), ['video'], 'no audio stream');
      assert.deepEqual([info[0].codec_name, info[0].width, info[0].height, info[0].r_frame_rate, info[0].pix_fmt], ['h264', 1920, 1080, '30/1', 'yuv420p']);

      const second = await render(`gen-${name}-b`, dir);
      const [a, b] = [await frameMd5(first), await frameMd5(second)];
      assert.equal(a.length, FRAMES);
      const differing = a.findIndex((hash, index) => hash !== b[index]);
      t.diagnostic(`${name}: framemd5 ${a.filter((hash, index) => hash === b[index]).length}/${a.length} identical; ${new Set(a).size} distinct frames`);
      assert.equal(differing, -1, `first differing frame: ${differing}`);
      assert.ok(new Set(a).size > FRAMES / 2, 'the frames change');
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir))).sort(), ['_shared', 'guard.js', 'index.html'], 'rendered from a copy: no _vendor/ or .hyperframes/ in the scene folder');
    });

    it(`${name}: POST /lint is clean (shape rules and hyperframes lint), and the folder is not changed`, { timeout: 120_000 }, async (t) => {
      const dir = await stage(name, `generated/lint-${name}`);
      const response = await api.request('POST', '/lint', { body: { composition_dir: dir } });
      assert.equal(response.status, 200, JSON.stringify(response.body));
      t.diagnostic(`/lint ${name}: ${JSON.stringify(response.body)}`);
      assert.deepEqual(response.body, { ok: true, errors: [], warnings: [] });
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir))).sort(), ['_shared', 'guard.js', 'index.html'], 'no _vendor written into the original');
    });

    it(`${name}: POST /snapshots gives stills`, { timeout: 120_000 }, async () => {
      const dir = await stage(name, `generated/still-${name}`);
      const response = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [0.5, 2, 3.5], output_dir: `stills/${name}`, variables: { fade_in_ms: 0 } } });
      assert.equal(response.status, 200, JSON.stringify(response.body));
      assert.equal(response.body.paths.length, 3);
      const sizes = await Promise.all(response.body.paths.map(async (file) => (await readFile(path.join(media.mediaRoot, file))).length));
      assert.ok(sizes.every((size) => size > 10_000), `PNG sizes ${sizes}`);
    });
  }

  it('/health reports the pinned three version', async () => {
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.status, 200);
    assert.equal(health.body.three, '0.187.0');
    assert.equal(health.body.three, JSON.parse(await readFile(path.join(import.meta.dirname, '..', 'package.json'), 'utf8')).dependencies.three);
  });
});
