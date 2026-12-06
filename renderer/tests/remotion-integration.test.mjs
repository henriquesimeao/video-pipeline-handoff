import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { copyFile, mkdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { REMOTION_TEMPLATES as TEMPLATE_KEYS } from '../lib/args.mjs';
import { REMOTION_CHILD } from '../lib/config.mjs';
import { runProcess } from '../lib/process.mjs';
import { framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { countFrames, makeNarration } from './support/media-fixtures.mjs';
import { makeSampleMedia } from './support/sample-media.mjs';

/**
 * Real Remotion (bundle from the image, chrome-headless-shell, compositor) next to real HyperFrames on the same
 * templates and variables (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/remotion-integration.test.mjs
 *
 * Besides the assertions it reports (t.diagnostic) the render time of each template at 4 s and 30 s with both
 * engines, and the similarity (SSIM, PSNR) of the frame at 50 % of the 4 s renders; both PNGs are written to
 * `<temp>/compare/<key>-<engine>.png` (path in the diagnostics).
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

/** Same sample variables as the HyperFrames template tests (what T14c/T16b send for a scene of that kind). */
const SAMPLES = {
  image_motion: { image: 'media/image.jpg', motion: 'pan_left' },
  timeline: { year: '1854', label: 'Elisha Otis demonstrates the safety brake', section: 'History' },
  labeled_diagram: { image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl', section: 'How it works' },
  narrator_card: { channel_name: 'Everyday Engineering', section: 'How it works' },
  // The sample clip (4 s, 25 fps; the service fits it: 1× in the 4 s scenes, 0.8× + hold in the 30 s ones).
  character_clip: { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 },
};
const COMMON = { fade_in_ms: 300, fade_out_ms: 300, color_primary: '#f59e0b', logo: 'media/logo.png', on_screen_text: 'The brake engages if the rope snaps' };

const variablesFor = (key, frames) => ({ ...COMMON, ...SAMPLES[key], duration_s: Number(framesToSeconds(frames, FPS)) });

async function probe(file) {
  const video = await runProcess(['ffprobe'], [
    '-v', 'error', '-select_streams', 'v:0', '-count_frames',
    '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,pix_fmt,nb_read_frames,color_space,time_base,has_b_frames', '-of', 'json', file,
  ], { timeoutMs: 120_000 });
  const audio = await runProcess(['ffprobe'], ['-v', 'error', '-select_streams', 'a', '-show_entries', 'stream=index', '-of', 'csv=p=0', file], { timeoutMs: 60_000 });

  return { ...JSON.parse(video.stdout).streams[0], audio_streams: audio.stdout.trim() === '' ? 0 : audio.stdout.trim().split('\n').length };
}

/** One frame of a video as PNG. */
async function framePng(video, frame, png) {
  await mkdir(path.dirname(png), { recursive: true });
  const result = await runProcess(['ffmpeg'], ['-v', 'error', '-y', '-i', video, '-vf', `select=eq(n\\,${frame})`, '-frames:v', '1', png], { timeoutMs: 60_000 });
  assert.equal(result.code, 0, result.tail.join(' | '));
}

/** SSIM (All) and PSNR (average) of two same-size images. */
async function similarity(a, b) {
  const ssim = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', a, '-i', b, '-lavfi', 'ssim', '-f', 'null', '-'], { timeoutMs: 60_000 });
  const psnr = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', a, '-i', b, '-lavfi', 'psnr', '-f', 'null', '-'], { timeoutMs: 60_000 });

  return {
    ssim: Number(/All:([\d.]+)/.exec(ssim.tail.join('\n'))?.[1]),
    psnr: Number(/average:([\d.]+|inf)/.exec(psnr.tail.join('\n'))?.[1]),
  };
}

describe('real Remotion engine', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let sample;
  /** @type {Record<string, Record<string, string>>} 4 s render output per key and engine */
  const renders = {};

  before(async () => {
    media = await makeMediaRoot();
    sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample'));
    api = await startService(media, {
      commands: realCommands,
      gsapFile: process.env.GSAP_FILE,
      remotionBundleDir: process.env.REMOTION_BUNDLE_DIR,
      renderTimeoutMs: 600_000,
      snapshotTimeoutMs: 120_000,
    });
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  /** Remotion scene folder: only media/ (what T16b's writer makes). */
  async function remotionFolder(dir, key) {
    const absolute = path.join(media.mediaRoot, dir, 'media');
    await mkdir(absolute, { recursive: true });
    await copyFile(key === 'labeled_diagram' ? sample.diagram : sample.photo, path.join(absolute, 'image.jpg'));
    await copyFile(sample.logo, path.join(absolute, 'logo.png'));
    await copyFile(sample.clip, path.join(absolute, 'clip.mp4'));

    return dir;
  }

  async function finished(kind, id, timeoutMs) {
    return waitFor(async () => {
      const response = await api.request('GET', `/${kind}/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, timeoutMs);
  }

  /** Renders one scene with either engine; returns the status, wall time and absolute output path. */
  async function render(engine, key, frames, id) {
    let body;
    if (engine === 'remotion') {
      const dir = await remotionFolder(`rscenes/${id}`, key);
      body = { id, engine, template: key, composition_dir: dir, output: `renders/${id}/scene.mp4`, fps: FPS, frames, video_bitrate: '20M', variables: variablesFor(key, frames) };
    } else {
      const dir = `hscenes/${id}`;
      await stageTemplate({
        key,
        targetDir: path.join(media.mediaRoot, dir),
        durationS: Number(framesToSeconds(frames, FPS)),
        media: { 'image.jpg': key === 'labeled_diagram' ? sample.diagram : sample.photo, 'logo.png': sample.logo, 'clip.mp4': sample.clip },
      });
      body = { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M', variables: variablesFor(key, frames) };
    }
    const started = Date.now();
    const submitted = await api.request('POST', '/renders', { body });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    assert.equal(submitted.body.engine, engine);
    const done = await finished('renders', id, 590_000);
    assert.equal(done.status, 'done', JSON.stringify(done));

    return { done, seconds: (Date.now() - started) / 1000, file: path.join(media.mediaRoot, done.output) };
  }

  it('reports Remotion in /health; remotion_bundle = sha256 of the real bundle content (= the build manifest)', async (t) => {
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.status, 200, JSON.stringify(health.body));
    assert.equal(health.body.remotion, '4.0.548');
    assert.match(health.body.remotion_bundle, /^[0-9a-f]{64}$/);
    const manifest = JSON.parse(await readFile(path.join(process.env.REMOTION_BUNDLE_DIR, 'bundle.json'), 'utf8'));
    assert.equal(health.body.remotion_bundle, manifest.bundle_sha256);
    // Independent check with sha256sum over the same definition (sorted paths, `<path>\0<bytes>\0`).
    const listing = await runProcess(['find'], [process.env.REMOTION_BUNDLE_DIR, '-type', 'f', '!', '-name', 'bundle.json', '-printf', '%P\n'], { timeoutMs: 30_000 });
    const hash = createHash('sha256');
    for (const relative of listing.stdout.trim().split('\n').sort()) {
      hash.update(`${relative}\0`).update(await readFile(path.join(process.env.REMOTION_BUNDLE_DIR, relative))).update('\0');
    }
    assert.equal(health.body.remotion_bundle, hash.digest('hex'));
    t.diagnostic(`/health: ${JSON.stringify(health.body)}; bundle files: ${listing.stdout.trim().split('\n').length}`);
  });

  for (const key of TEMPLATE_KEYS) {
    it(`${key}: Remotion renders exactly 120 frames, 1920x1080, 30 fps, H.264 yuv420p, no audio; HyperFrames the same scene`, { timeout: 600_000 }, async (t) => {
      renders[key] = {};
      for (const engine of ['remotion', 'hyperframes']) {
        const { done, seconds, file } = await render(engine, key, 120, `cmp-${engine}-${key.replace(/_/g, '-')}-4s`);
        const info = await probe(file);
        t.diagnostic(`${key} ${engine} 4 s: render ${seconds.toFixed(1)} s, ${done.size_bytes} bytes, ${JSON.stringify(info)}`);
        assert.equal(info.codec_name, 'h264');
        assert.equal(info.width, 1920);
        assert.equal(info.height, 1080);
        assert.equal(info.r_frame_rate, '30/1');
        assert.equal(Number(info.nb_read_frames), 120);
        if (engine === 'remotion') {
          assert.equal(info.pix_fmt, 'yuv420p');
          assert.equal(info.audio_streams, 0);
          assert.equal(info.color_space, 'bt709');
        }
        renders[key][engine] = file;
      }
      const [rmInfo, hfInfo] = await Promise.all([probe(renders[key].remotion), probe(renders[key].hyperframes)]);
      assert.equal(rmInfo.time_base, hfInfo.time_base, 'same time base as the HyperFrames scene (concat in /assemblies)');

      const pngs = {};
      for (const engine of ['hyperframes', 'remotion']) {
        pngs[engine] = path.join(media.base, 'compare', `${key}-${engine}.png`);
        await framePng(renders[key][engine], 60, pngs[engine]);
      }
      const score = await similarity(pngs.hyperframes, pngs.remotion);
      t.diagnostic(`${key} frame 60 (50 %): SSIM ${score.ssim}, PSNR ${score.psnr} dB; ${pngs.hyperframes} / ${pngs.remotion}`);
      assert.ok(score.ssim > 0.9, `the two engines should draw the same scene (SSIM ${score.ssim})`);
    });
  }

  for (const key of TEMPLATE_KEYS) {
    it(`${key}: 30 s render time with both engines (900 frames)`, { timeout: 1_200_000 }, async (t) => {
      for (const engine of ['remotion', 'hyperframes']) {
        const { seconds, file } = await render(engine, key, 900, `bench-${engine}-${key.replace(/_/g, '-')}-30s`);
        const frames = await countFrames(file);
        t.diagnostic(`${key} ${engine} 30 s: render ${seconds.toFixed(1)} s (${(seconds / 30).toFixed(2)} s per video second), ${frames} frames`);
        assert.equal(frames, 900);
      }
    });
  }

  it('assembles one HyperFrames scene and one Remotion scene (contract compatible)', { timeout: 600_000 }, async (t) => {
    const hf = await render('hyperframes', 'timeline', 127, 'mix-hf-timeline');
    const rm = await render('remotion', 'narrator_card', 50, 'mix-rm-narrator');
    await makeNarration(path.join(media.mediaRoot, 'mix', 'narration.wav'), 5.5);

    const started = Date.now();
    const submitted = await api.request('POST', '/assemblies', {
      body: {
        id: 'mix-final',
        scenes: [{ path: hf.done.output, frames: 127 }, { path: rm.done.output, frames: 50 }],
        narration: 'mix/narration.wav',
        output: 'renders/mix-final/final.mp4',
      },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished('assemblies', 'mix-final', 300_000);
    assert.equal(done.status, 'done', JSON.stringify(done));
    t.diagnostic(`mixed assembly: ${((Date.now() - started) / 1000).toFixed(1)} s; ${JSON.stringify({ frames: done.frames, duration_ms: done.duration_ms, loudness: done.loudness, video: done.video, warnings: done.warnings })}`);
    assert.equal(done.frames, 177);
    assert.equal(await countFrames(path.join(media.mediaRoot, done.output)), 177);
    assert.deepEqual(done.video, { codec: 'h264', profile: 'High', width: 1920, height: 1080, fps: 30, gop: 15 });

    // The picture of each segment is its scene (T16d): frame k of a scene = frame start + k of the final, after the
    // delivery re-encode (8M), and the whole final decodes without a single error.
    const final = path.join(media.mediaRoot, done.output);
    const decode = await runProcess(['ffmpeg'], ['-v', 'error', '-xerror', '-i', final, '-f', 'null', '-'], { timeoutMs: 120_000 });
    assert.equal(decode.code, 0, decode.tail.join(' | '));
    assert.deepEqual(decode.tail, [], 'clean decode: no error lines');
    for (const [label, scene, sceneFrame, finalFrame] of [['HyperFrames timeline', hf.file, 60, 60], ['Remotion narrator_card', rm.file, 25, 127 + 25], ['Remotion narrator_card end', rm.file, 40, 127 + 40]]) {
      const ours = path.join(media.base, 'mix', `${label.replace(/\W+/g, '-')}-scene.png`);
      const theirs = path.join(media.base, 'mix', `${label.replace(/\W+/g, '-')}-final.png`);
      await framePng(scene, sceneFrame, ours);
      await framePng(final, finalFrame, theirs);
      const score = await similarity(ours, theirs);
      t.diagnostic(`${label}: scene frame ${sceneFrame} vs final frame ${finalFrame}: SSIM ${score.ssim}, PSNR ${score.psnr} dB`);
      assert.ok(score.ssim > 0.97, `${label}: SSIM ${score.ssim}`);
    }
  });
});
