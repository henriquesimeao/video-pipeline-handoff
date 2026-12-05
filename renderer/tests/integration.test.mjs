import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';

/**
 * Real HyperFrames, Chrome and FFmpeg (inside the renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};

describe('real HyperFrames', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  it('renders the smoke fixture and takes snapshots with variables over HTTP', { timeout: 180_000 }, async () => {
    const media = await makeMediaRoot();
    const api = await startService(media, {
      commands: realCommands,
      gsapFile: process.env.GSAP_FILE,
      workers: 1,
      renderTimeoutMs: 170_000,
      snapshotTimeoutMs: 120_000,
    });
    try {
      const health = await api.request('GET', '/health', { token: null });
      assert.equal(health.body.ok, true, JSON.stringify(health.body));

      const submitted = await api.request('POST', '/renders', {
        body: { id: 'it-smoke', composition_dir: 'compositions/smoke', output: 'renders/it-smoke/smoke.mp4', quality: 'draft', video_bitrate: '8M', variables: { title: 'Integration' } },
      });
      assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
      const done = await waitFor(async () => {
        const response = await api.request('GET', '/renders/it-smoke');
        return ['done', 'failed'].includes(response.body.status) ? response.body : null;
      }, 170_000);
      assert.equal(done.status, 'done', JSON.stringify(done));
      assert.ok(Math.abs(done.duration_ms - 3000) <= 100, `duration ${done.duration_ms}`);

      const probe = await runProcess(['ffprobe'], [
        '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height,r_frame_rate', '-of', 'csv=p=0',
        path.join(media.mediaRoot, done.output),
      ]);
      assert.equal(probe.stdout.trim(), '1920,1080,30/1');

      const plain = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1.5], output_dir: 'thumbs/plain' } });
      const custom = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1.5], output_dir: 'thumbs/custom', variables: { title: 'Outro título', background: '#991b1b' } } });
      assert.equal(plain.status, 200, JSON.stringify(plain.body));
      assert.equal(custom.status, 200, JSON.stringify(custom.body));
      const [plainPng, customPng] = await Promise.all([plain, custom].map((response) => readFile(path.join(media.mediaRoot, response.body.paths[0]))));
      assert.equal(plainPng.subarray(1, 4).toString(), 'PNG');
      assert.notDeepEqual(plainPng, customPng, 'variables must change the still');
    } finally {
      await api.close();
      await media.cleanup();
    }
  });
});
