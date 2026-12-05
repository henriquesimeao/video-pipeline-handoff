import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { TEMPLATE_KEYS, TEMPLATES_ROOT, stageTemplate } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { makeSampleMedia } from './support/sample-media.mjs';

/**
 * Real HyperFrames + Chrome on the scene templates (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const DURATION_S = 4;

/** Sample variables per template (what T14c sends for a scene of that kind). */
const SAMPLES = {
  image_motion: { image: 'media/image.jpg', motion: 'pan_left' },
  timeline: { year: '1854', label: 'Elisha Otis demonstrates the safety brake', section: 'History' },
  labeled_diagram: { image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl', section: 'How it works' },
  narrator_card: { channel_name: 'Everyday Engineering', section: 'How it works' },
};
const COMMON = { duration_s: DURATION_S, fade_in_ms: 300, fade_out_ms: 300, color_primary: '#f59e0b', logo: 'media/logo.png' };

async function lint(dir) {
  const result = await runProcess(['hyperframes'], ['lint', '--json', dir], { timeoutMs: 60_000 });
  const findings = JSON.parse(result.stdout);

  return { code: result.code, errors: findings.errorCount, warnings: findings.warningCount, findings: findings.findings };
}

describe('real scene templates', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;

  before(async () => {
    media = await makeMediaRoot();
    const sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample'));
    for (const key of TEMPLATE_KEYS) {
      await stageTemplate({
        key,
        targetDir: path.join(media.mediaRoot, 'scenes', key),
        durationS: DURATION_S,
        media: { 'image.jpg': key === 'labeled_diagram' ? sample.diagram : sample.photo, 'logo.png': sample.logo },
      });
    }
    api = await startService(media, { commands: realCommands, gsapFile: process.env.GSAP_FILE, renderTimeoutMs: 170_000, snapshotTimeoutMs: 120_000 });
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  for (const key of TEMPLATE_KEYS) {
    it(`${key}: lint is clean (template folder and staged scene)`, { timeout: 120_000 }, async () => {
      for (const dir of [path.join(TEMPLATES_ROOT, key, 'landscape'), path.join(media.mediaRoot, 'scenes', key)]) {
        const result = await lint(dir);
        assert.deepEqual([result.errors, result.warnings], [0, 0], `${dir}: ${JSON.stringify(result.findings)}`);
      }
    });

    it(`${key}: snapshot with sample variables; on_screen_text changes it`, { timeout: 180_000 }, async () => {
      const take = async (name, variables) => {
        const response = await api.request('POST', '/snapshots', {
          body: { composition_dir: `scenes/${key}`, at: [2], output_dir: `stills/${key}/${name}`, variables },
        });
        assert.equal(response.status, 200, JSON.stringify(response.body));
        return readFile(path.join(media.mediaRoot, response.body.paths[0]));
      };
      const plain = await take('plain', { ...COMMON, ...SAMPLES[key] });
      const withText = await take('text', { ...COMMON, ...SAMPLES[key], on_screen_text: 'The brake engages if the rope snaps' });
      assert.equal(plain.subarray(1, 4).toString(), 'PNG');
      assert.ok(plain.length > 10_000, `PNG of ${plain.length} bytes`);
      assert.notDeepEqual(plain, withText, 'on_screen_text must change the still');
    });

    it(`${key}: renders 4 s at 1920x1080, 30 fps`, { timeout: 180_000 }, async (t) => {
      const id = `tpl-${key.replace(/_/g, '-')}`;
      const started = Date.now();
      const submitted = await api.request('POST', '/renders', {
        body: {
          id,
          composition_dir: `scenes/${key}`,
          output: `renders/${id}/scene.mp4`,
          quality: 'high',
          video_bitrate: '20M',
          variables: { ...COMMON, ...SAMPLES[key], on_screen_text: 'The brake engages if the rope snaps' },
        },
      });
      assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
      const done = await waitFor(async () => {
        const response = await api.request('GET', `/renders/${id}`);
        return ['done', 'failed'].includes(response.body.status) ? response.body : null;
      }, 170_000);
      assert.equal(done.status, 'done', JSON.stringify(done));
      t.diagnostic(`${key}: render time ${((Date.now() - started) / 1000).toFixed(1)} s, ${done.size_bytes} bytes, ${done.duration_ms} ms`);
      assert.ok(Math.abs(done.duration_ms - DURATION_S * 1000) <= 34, `duration ${done.duration_ms}`);
      const probe = await runProcess(['ffprobe'], [
        '-v', 'error', '-select_streams', 'v:0', '-count_frames', '-show_entries', 'stream=width,height,r_frame_rate,nb_read_frames,profile', '-of', 'csv=p=0',
        path.join(media.mediaRoot, done.output),
      ], { timeoutMs: 60_000 });
      assert.equal(probe.stdout.trim(), 'High,1920,1080,30/1,120');
    });
  }
});
