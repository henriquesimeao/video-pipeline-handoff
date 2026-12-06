import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { loadConfig } from '../lib/config.mjs';
import { treeBytes } from '../lib/generated.mjs';
import { framesToSeconds } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { samplePage, stageGenerated } from './support/generated-fixtures.mjs';

/**
 * T24g L2: the peak size of a job's `work/tmp` (Chrome profile + HyperFrames temporaries) for a 60 s generated scene
 * (the SVG sample page), sampled every 200 ms while the render runs (real HyperFrames + Chrome, renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/generated-temp-integration.test.mjs
 * GENERATED_TEMP_MAX_MB must keep at least 4x headroom over the peak (and never go below 256).
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const FPS = 30;
const SECONDS = 60;

describe('generated_animation temp size of a 60 s scene', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;

  before(async () => {
    media = await makeMediaRoot();
    api = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, threeDir: process.env.THREE_DIR,
      renderTimeoutMs: 400_000, generatedTimeoutBaseMs: 400_000,
    });
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  it(`peak work/tmp of a ${SECONDS} s SVG scene stays 4x under the GENERATED_TEMP_MAX_MB default`, { timeout: 450_000 }, async (t) => {
    const dir = 'generated/temp-60s';
    await stageGenerated(path.join(media.mediaRoot, dir), await samplePage('svg'), { durationS: Number(framesToSeconds(SECONDS * FPS, FPS)) });
    const id = 'gen-temp-60s';
    const submitted = await api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M', variables: { fade_in_ms: 0, fade_out_ms: 150 } } });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const tmp = path.join(media.mediaRoot, 'renders', '.service', id, 'work', 'tmp');
    const work = path.join(media.mediaRoot, 'renders', '.service', id, 'work');
    let peakTmp = 0;
    let peakWork = 0;
    const sampler = setInterval(async () => {
      peakTmp = Math.max(peakTmp, await treeBytes(tmp));
      peakWork = Math.max(peakWork, await treeBytes(work));
    }, 200);
    const started = Date.now();
    const done = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 420_000);
    clearInterval(sampler);
    const mb = (bytes) => (bytes / (1024 * 1024)).toFixed(1);
    const limitMb = loadConfig({ RENDERER_TOKEN: 't'.repeat(16) }).generatedTempMaxBytes / (1024 * 1024);
    process.stdout.write(`# generated temp: ${JSON.stringify({ video_s: SECONDS, render_s: (Date.now() - started) / 1000, peak_tmp_mb: mb(peakTmp), peak_work_mb: mb(peakWork), default_limit_mb: limitMb })}\n`);
    t.diagnostic(`peak work/tmp ${mb(peakTmp)} MB, peak work/ ${mb(peakWork)} MB, default limit ${limitMb} MB`);
    assert.equal(done.status, 'done', JSON.stringify(done));
    assert.ok(limitMb >= 256, 'never below 256 MB');
    assert.ok(limitMb * 1024 * 1024 >= 4 * peakTmp, `limit ${limitMb} MB is under 4x the peak ${mb(peakTmp)} MB`);
  });
});
