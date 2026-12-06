import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { TEMPLATE_KEYS, TEMPLATES_ROOT, framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { countFrames, frameChroma, makeNarration } from './support/media-fixtures.mjs';
import { writeLottieFixtures } from './support/lottie-fixtures.mjs';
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
  // The sample clip (4 s, 25 fps): in a 4 s scene it plays at 1×; the service fits it (lib/clip.mjs).
  character_clip: { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 },
  // The generated grey-ramp animation (2 s at 30 fps): in a 4 s scene it plays at 0.8× then holds (lib/lottie-fit.mjs).
  lottie: { animation: 'media/animation.json', animation_frames: 60, animation_fps: 30, loopable: false, layout: 'full' },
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
    const lottie = await writeLottieFixtures(path.join(media.base, 'sample-lottie'));
    for (const key of TEMPLATE_KEYS) {
      await stageTemplate({
        key,
        targetDir: path.join(media.mediaRoot, 'scenes', key),
        durationS: DURATION_S,
        media: { 'image.jpg': key === 'labeled_diagram' ? sample.diagram : sample.photo, 'logo.png': sample.logo, 'clip.mp4': sample.clip, 'animation.json': lottie.json },
      });
    }
    api = await startService(media, { commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, renderTimeoutMs: 170_000, snapshotTimeoutMs: 120_000 });
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  it('thumbnail: lint is clean (template folder)', { timeout: 120_000 }, async () => {
    const dir = path.join(TEMPLATES_ROOT, 'thumbnail', 'landscape');
    const result = await lint(dir);
    assert.deepEqual([result.errors, result.warnings], [0, 0], `${dir}: ${JSON.stringify(result.findings)}`);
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

  /** Renders a staged scene through /renders and returns its status and decoded frame count. */
  async function renderScene(id, compositionDir, variables) {
    const started = Date.now();
    const submitted = await api.request('POST', '/renders', {
      body: { id, composition_dir: compositionDir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M', variables },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);
    assert.equal(done.status, 'done', JSON.stringify(done));

    return { done, seconds: (Date.now() - started) / 1000, frames: await countFrames(path.join(media.mediaRoot, done.output)) };
  }

  it('renders fractional lengths to the frame (H1): ceil(data-duration × fps); n / fps with 6 decimals is exactly n', { timeout: 400_000 }, async (t) => {
    const sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample-frac'));
    const cases = [
      // [label, template, data-duration written, expected frames]
      ['4.21 s', 'image_motion', 4.21, 127],
      ['127/30 s', 'timeline', Number(framesToSeconds(127)), 127],
      ['50/30 s', 'narrator_card', Number(framesToSeconds(50)), 50],
    ];
    for (const [label, key, seconds, expected] of cases) {
      const dir = `frac/${key}-${expected}`;
      await stageTemplate({ key, targetDir: path.join(media.mediaRoot, dir), durationS: seconds, media: { 'image.jpg': sample.photo, 'logo.png': sample.logo } });
      const html = await readFile(path.join(media.mediaRoot, dir, 'index.html'), 'utf8');
      // duration_s is deliberately wrong: templates read the length from the root data-duration (L8).
      const fade = key === 'image_motion' ? { fade_color: '#ff0000', fade_in_ms: 300 } : {};
      const { done, seconds: wall, frames } = await renderScene(`frac-${key.replace(/_/g, '-')}-${expected}`, dir, { ...COMMON, ...SAMPLES[key], ...fade, duration_s: 9 });
      t.diagnostic(`${label} (${key}, data-duration="${/data-duration="([^"]+)"/.exec(html)[1]}"): ${frames} frames, ${done.duration_ms} ms, render ${wall.toFixed(1)} s`);
      assert.equal(frames, expected, label);
      if (key === 'image_motion') {
        // The fade starts fully in fade_color (red: high V), and the last frame ends in it too (decision 90).
        const chroma = await frameChroma(path.join(media.mediaRoot, done.output));
        t.diagnostic(`fade_color #ff0000: V ${chroma[0].toFixed(0)} on the first frame, ${chroma[60].toFixed(0)} mid-scene, ${chroma.at(-1).toFixed(0)} on the last`);
        assert.ok(chroma[0] > 200 && chroma.at(-1) > 200 && chroma[60] < 180);
      }
    }
  });

  it('assembles real HyperFrames scene MP4s with their frame counts', { timeout: 400_000 }, async (t) => {
    const sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample-asm'));
    const scenes = [['timeline', 127], ['narrator_card', 50]];
    const paths = [];
    for (const [key, frames] of scenes) {
      const dir = `asm/${key}`;
      await stageTemplate({ key, targetDir: path.join(media.mediaRoot, dir), durationS: Number(framesToSeconds(frames)), media: { 'image.jpg': sample.photo, 'logo.png': sample.logo } });
      const { done, frames: rendered } = await renderScene(`asm-${key.replace(/_/g, '-')}`, dir, { ...COMMON, ...SAMPLES[key], fade_in_ms: key === 'timeline' ? 0 : 150, fade_out_ms: 150 });
      assert.equal(rendered, frames);
      paths.push({ path: done.output, frames });
    }
    await makeNarration(path.join(media.mediaRoot, 'asm', 'narration.wav'), 5.5);

    const started = Date.now();
    const submitted = await api.request('POST', '/assemblies', { body: { id: 'asm-hf', scenes: paths, narration: 'asm/narration.wav', output: 'renders/asm-hf/final.mp4' } });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await waitFor(async () => {
      const response = await api.request('GET', '/assemblies/asm-hf');
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);
    assert.equal(done.status, 'done', JSON.stringify(done));
    t.diagnostic(`assembly of HyperFrames scenes: ${((Date.now() - started) / 1000).toFixed(1)} s; ${JSON.stringify({ frames: done.frames, duration_ms: done.duration_ms, padded_ms: done.padded_ms, loudness: done.loudness, video: done.video })}`);
    assert.equal(done.frames, 177);
    assert.equal(await countFrames(path.join(media.mediaRoot, done.output)), 177);
    assert.equal(done.duration_ms, 5900);
    assert.deepEqual(done.video, { codec: 'h264', profile: 'High', width: 1920, height: 1080, fps: 30, gop: 15 });
    const colour = await runProcess(['ffprobe'], ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=color_space,color_primaries,color_transfer,color_range', '-of', 'csv=p=0', path.join(media.mediaRoot, done.output)], { timeoutMs: 60_000 });
    assert.equal(colour.stdout.trim(), 'tv,bt709,bt709,bt709', 'BT.709 tags on the delivered file (L3)');
  });
});
