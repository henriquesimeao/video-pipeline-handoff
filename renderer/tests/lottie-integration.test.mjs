import assert from 'node:assert/strict';
import { copyFile, mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { lottieFit, lottieFrameAt } from '../lib/lottie-fit.mjs';
import { runProcess } from '../lib/process.mjs';
import { framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { MANIFEST, sha256File } from '../lib/vendor.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { countFrames, makeNarration } from './support/media-fixtures.mjs';
import { frameFromLuma, makeLottieAnimation, writeLottieFixtures } from './support/lottie-fixtures.mjs';
import { makeSampleMedia } from './support/sample-media.mjs';

/**
 * Real HyperFrames + Chrome + dotLottie on the `lottie` template (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/lottie-integration.test.mjs
 *
 * The test animation (tests/support/lottie-fixtures.mjs, 60 frames at 30 fps = 2 s) is a grey ramp from black to
 * white, so the luma at the centre of the animation says which animation frame each video frame shows; every case
 * compares that, frame by frame, with lottieFrameAt() of the plan (lib/lottie-fit.mjs).
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const FPS = 30;
const ANIMATION = { frames: 60, fps: 30 };
/** Centre of the contain-fit square animation for each layout (template STAGES; crop 80×80 around it). */
const CENTRE = { full: [960, 588], 'full-text': [960, 465], right: [1392, 540] };
/** A measured frame may differ from the plan by this much (encoding of the grey + the player's rounding). */
const FRAME_TOLERANCE = 0.6;

/** Per-frame mean luma of an 80×80 crop centred on `centre`. */
async function cropLuma(file, [x, y]) {
  const result = await runProcess(['ffmpeg'], [
    '-hide_banner', '-nostats', '-i', file, '-map', '0:v:0',
    '-vf', `crop=80:80:${x - 40}:${y - 40},signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG:file=-`, '-f', 'null', '-',
  ], { timeoutMs: 120_000, stdoutLimit: 16 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return [...result.stdout.matchAll(/lavfi\.signalstats\.YAVG=([\d.]+)/g)].map((match) => Number(match[1]));
}

/** Per-frame MD5 of the decoded video (`-f framemd5`). */
async function frameMd5(file) {
  const result = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', file, '-map', '0:v:0', '-f', 'framemd5', '-'], { timeoutMs: 120_000, stdoutLimit: 16 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return result.stdout.split('\n').filter((line) => line && !line.startsWith('#')).map((line) => line.split(',').at(-1).trim());
}

async function streams(file) {
  const result = await runProcess(['ffprobe'], ['-v', 'error', '-show_entries', 'stream=codec_type,codec_name,profile,width,height,r_frame_rate,pix_fmt', '-of', 'json', file], { timeoutMs: 60_000 });

  return JSON.parse(result.stdout).streams;
}

describe('real lottie template', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let fixtures;
  const timings = [];

  before(async () => {
    media = await makeMediaRoot();
    fixtures = await writeLottieFixtures(path.join(media.base, 'lottie'), ANIMATION);
    api = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, renderTimeoutMs: 170_000, snapshotTimeoutMs: 120_000,
    });
  });

  after(async () => {
    if (timings.length > 0) {
      process.stdout.write(`# lottie render times: ${JSON.stringify(timings)}\n`);
    }
    await api?.close();
    await media?.cleanup();
  });

  /** Stages a lottie scene of `frames` frames and renders it through /renders of `service`; returns the final job status. */
  async function runLottie(service, id, frames, variables, { file = 'json', source = null, patchHtml = null } = {}) {
    const dir = `lottie/${id}`;
    await stageTemplate({
      key: 'lottie', targetDir: path.join(media.mediaRoot, dir), durationS: Number(framesToSeconds(frames, FPS)),
      media: { [`animation.${file}`]: source ?? (file === 'json' ? fixtures.json : fixtures.lottie) },
    });
    if (patchHtml) {
      const page = path.join(media.mediaRoot, dir, 'index.html');
      const original = await readFile(page, 'utf8');
      const patched = patchHtml(original);
      assert.notEqual(patched, original, 'the patch changed the page');
      await writeFile(page, patched);
    }
    const started = Date.now();
    const submitted = await service.request('POST', '/renders', {
      body: {
        id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M',
        variables: {
          duration_s: Number(framesToSeconds(frames, FPS)), fade_in_ms: 0, fade_out_ms: 0,
          animation: `media/animation.${file}`, animation_frames: ANIMATION.frames, animation_fps: ANIMATION.fps, ...variables,
        },
      },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const finished = await waitFor(async () => {
      const response = await service.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);

    return { finished, seconds: (Date.now() - started) / 1000, dir: path.join(media.mediaRoot, dir) };
  }

  /** {@link runLottie} on the main service, which must succeed. */
  async function renderLottie(id, frames, variables, options = {}) {
    const { finished: done, seconds, dir } = await runLottie(api, id, frames, variables, options);
    assert.equal(done.status, 'done', JSON.stringify(done));
    timings.push({ id, video_s: frames / FPS, render_s: Number(seconds.toFixed(1)), s_per_video_s: Number((seconds / (frames / FPS)).toFixed(2)) });

    return { done, file: path.join(media.mediaRoot, done.output), dir };
  }

  /** Frame count, format and the animation frame on screen compared with the plan, frame by frame. */
  async function assertFit(t, file, frames, { loopable = false, centre = CENTRE.full, mode }) {
    assert.equal(await countFrames(file), frames, 'exact frame count');
    const info = await streams(file);
    assert.deepEqual(info.map((stream) => stream.codec_type), ['video'], 'no audio stream');
    assert.deepEqual([info[0].codec_name, info[0].width, info[0].height, info[0].r_frame_rate, info[0].pix_fmt], ['h264', 1920, 1080, '30/1', 'yuv420p']);

    const plan = lottieFit({ animationFrames: ANIMATION.frames, animationFps: ANIMATION.fps, sceneFrames: frames, fps: FPS, loopable });
    assert.equal(plan.mode, mode);
    const lumas = await cropLuma(file, centre);
    assert.equal(lumas.length, frames);
    const measured = lumas.map((luma) => frameFromLuma(luma, ANIMATION.frames));
    const expected = Array.from({ length: frames }, (_, k) => lottieFrameAt(plan, k / FPS));
    const worst = Math.max(...measured.map((value, k) => Math.abs(value - expected[k])));
    t.diagnostic(`${mode} (${frames} frames, rate ${plan.rate.toFixed(3)}, speed ${plan.speed.toFixed(3)}): measured frames ${measured.slice(0, 4).map((v) => v.toFixed(1))} … ${measured.slice(-4).map((v) => v.toFixed(1))}; worst |Δ| ${worst.toFixed(2)} frames`);
    assert.ok(worst <= FRAME_TOLERANCE, `animation frame off by ${worst.toFixed(2)}`);
    assert.ok(Math.max(...lumas) - Math.min(...lumas) > 40, 'the frames change');

    return { plan, measured, expected };
  }

  it('hold: a 2 s animation in a 3 s scene plays at 0.8× and holds its last frame (layout full)', { timeout: 180_000 }, async (t) => {
    const { file } = await renderLottie('lottie-hold', 90, {});
    const { measured, plan } = await assertFit(t, file, 90, { mode: 'hold' });
    const held = measured.slice(Math.ceil(plan.holdFromS * FPS));
    assert.ok(held.length >= 10 && held.every((value) => Math.abs(value - 59) <= FRAME_TOLERANCE), `last frame held: ${held.map((v) => v.toFixed(1))}`);
  });

  it('stretch: into 2.4 s (0.833×), full layout with on_screen_text above the lower third; two renders frame-identical', { timeout: 300_000 }, async (t) => {
    const variables = { on_screen_text: 'The small gear turns faster' };
    const first = await renderLottie('lottie-stretch-a', 72, variables);
    await assertFit(t, first.file, 72, { mode: 'stretch', centre: CENTRE['full-text'] });
    const second = await renderLottie('lottie-stretch-b', 72, variables);
    const [a, b] = [await frameMd5(first.file), await frameMd5(second.file)];
    assert.equal(a.length, 72);
    const differing = a.findIndex((hash, index) => hash !== b[index]);
    t.diagnostic(`framemd5: ${a.length - a.filter((hash, index) => hash !== b[index]).length}/${a.length} identical`);
    assert.equal(differing, -1, `first differing frame: ${differing}`);
    assert.deepEqual((await readdir(path.join(first.dir, '_vendor', 'dotlottie'))).sort(), ['LICENSE', 'dotlottie-player.wasm', 'index.js']);
  });

  it('cut: into 1 s (rate 2) and 1.5 s (rate 1.33, right layout with a title) at natural speed', { timeout: 300_000 }, async (t) => {
    const one = await renderLottie('lottie-cut-1s', 30, {});
    await assertFit(t, one.file, 30, { mode: 'cut' });
    const right = await renderLottie('lottie-cut-right', 45, { layout: 'right', section: 'Machine room', on_screen_text: 'Gears trade speed for force' });
    await assertFit(t, right.file, 45, { mode: 'cut', centre: CENTRE.right });
  });

  it('loopable: a 5 s scene loops the 2 s animation 2.5 times at natural speed (right layout)', { timeout: 180_000 }, async (t) => {
    const { file } = await renderLottie('lottie-loop', 150, { loopable: true, layout: 'right' });
    const { measured } = await assertFit(t, file, 150, { loopable: true, mode: 'loop', centre: CENTRE.right });
    for (const k of [0, 60, 120]) {
      assert.ok(measured[k] <= FRAME_TOLERANCE, `frame ${k} starts a loop (animation frame ${measured[k].toFixed(1)})`);
    }
  });

  it('a .lottie (dotLottie zip) shows the same frames as the JSON', { timeout: 300_000 }, async (t) => {
    const json = await renderLottie('lottie-json-1s', 30, {});
    const zip = await renderLottie('lottie-zip-1s', 30, { animation: 'media/animation.lottie' }, { file: 'lottie' });
    await assertFit(t, zip.file, 30, { mode: 'cut' });
    const [a, b] = [await cropLuma(json.file, CENTRE.full), await cropLuma(zip.file, CENTRE.full)];
    const worst = Math.max(...a.map((value, index) => Math.abs(value - b[index])));
    const md5 = [await frameMd5(json.file), await frameMd5(zip.file)];
    t.diagnostic(`.json vs .lottie: worst luma Δ ${worst.toFixed(2)}; framemd5 identical ${md5[0].filter((hash, index) => hash === md5[1][index]).length}/${md5[0].length}`);
    assert.ok(worst <= 1, `luma differs by ${worst}`);
  });

  it('animation with ip ≠ 0: the fit counts from ip (animation_frames = op − ip) and the player starts at its first frame (T22d)', { timeout: 180_000 }, async (t) => {
    const animation = makeLottieAnimation({ frames: ANIMATION.frames, fps: ANIMATION.fps, ip: 30 });
    assert.deepEqual([animation.ip, animation.op], [30, 90]);
    const source = path.join(media.base, 'lottie', 'animation-ip30.json');
    await writeFile(source, JSON.stringify(animation));
    const { file } = await renderLottie('lottie-ip30', 72, {}, { source });
    const { measured } = await assertFit(t, file, 72, { mode: 'stretch' });
    assert.ok(measured[0] <= FRAME_TOLERANCE, `the first scene frame shows the animation's first frame (${measured[0].toFixed(2)})`);
  });

  it('animation_frames or animation_fps that differ from the file fail the render, naming both values (T22d L1)', { timeout: 300_000 }, async () => {
    const frames = await runLottie(api, 'lottie-bad-frames', 30, { animation_frames: 61 });
    assert.equal(frames.finished.status, 'failed', JSON.stringify(frames.finished));
    assert.match(JSON.stringify(frames.finished), /animation_frames 61 but the player reports 60 frames/);
    const fps = await runLottie(api, 'lottie-bad-fps', 30, { animation_fps: 25 });
    assert.equal(fps.finished.status, 'failed', JSON.stringify(fps.finished));
    assert.match(JSON.stringify(fps.finished), /animation_fps 25 but the player reports 30 frames per second/);
    for (const result of [frames, fps]) {
      assert.ok(!(await readdir(path.join(media.mediaRoot, 'renders', result.finished.id)).catch(() => [])).includes('scene.mp4'), 'no scene video of a failed job');
    }
  });

  it('a WASM that does not load fails the render: no CDN fallback is tried, no scene with an empty stage (T22d L2)', { timeout: 300_000 }, async () => {
    // A vendor folder whose manifest matches its (corrupt) WASM, so the service trusts it and the page gets to load it.
    const real = process.env.DOTLOTTIE_DIR;
    const vendor = path.join(media.base, 'vendor-corrupt-wasm');
    await mkdir(vendor, { recursive: true });
    for (const name of ['index.js', 'LICENSE']) {
      await copyFile(path.join(real, name), path.join(vendor, name));
    }
    await writeFile(path.join(vendor, 'dotlottie-player.wasm'), 'this is not a WebAssembly module');
    const realManifest = JSON.parse(await readFile(path.join(real, MANIFEST), 'utf8'));
    const files = {};
    for (const name of ['index.js', 'dotlottie-player.wasm', 'LICENSE']) {
      files[name] = await sha256File(path.join(vendor, name));
    }
    await writeFile(path.join(vendor, MANIFEST), JSON.stringify({ ...realManifest, files }));

    const broken = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: vendor, renderTimeoutMs: 170_000, snapshotTimeoutMs: 120_000,
    });
    try {
      assert.equal((await broken.request('GET', '/health', { token: null })).body.dotlottie, realManifest.version, 'the service trusts this folder');
      const { finished } = await runLottie(broken, 'lottie-corrupt-wasm', 30, {});
      assert.equal(finished.status, 'failed', JSON.stringify(finished));
      assert.match(finished.error, /WASM loading failed from all sources/);
      assert.ok(!/jsdelivr|unpkg|network request blocked/.test(JSON.stringify(finished)), 'setWasmUrl keeps the library off the CDN fallbacks');
      assert.ok(!(await readdir(path.join(media.mediaRoot, 'renders', 'lottie-corrupt-wasm')).catch(() => [])).includes('scene.mp4'), 'no scene video with an empty stage');
    } finally {
      await broken.close();
    }
  });

  it('the guard itself, in real Chrome: the library\'s CDN URL (setWasmUrl removed from the page) is refused and fails the render (T22d L2)', { timeout: 300_000 }, async () => {
    const { finished } = await runLottie(api, 'lottie-cdn-guard', 30, {}, {
      patchHtml: (page) => page.replace(/^\s*DotLottie\.setWasmUrl\(.*\);\n/m, ''),
    });
    assert.equal(finished.status, 'failed', JSON.stringify(finished));
    assert.match(finished.error, /network request blocked \((fetch|XMLHttpRequest|WebAssembly\.\w+) https:\/\/(cdn\.jsdelivr\.net|unpkg\.com)\/[^ )]*dotlottie-player\.wasm\)/, 'the guard was hit by the library\'s CDN fetch');
    assert.ok(!(await readdir(path.join(media.mediaRoot, 'renders', 'lottie-cdn-guard')).catch(() => [])).includes('scene.mp4'));
  });

  it('/health reports the pinned dotlottie version', async () => {
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.status, 200);
    const manifest = JSON.parse(await readFile(path.join(process.env.DOTLOTTIE_DIR, 'manifest.json'), 'utf8'));
    assert.equal(health.body.dotlottie, manifest.version);
    assert.equal(health.body.dotlottie, JSON.parse(await readFile(path.join(import.meta.dirname, '..', 'package.json'), 'utf8')).dependencies['@lottiefiles/dotlottie-web']);
  });

  it('a mixed /assemblies with a lottie scene and a timeline scene', { timeout: 300_000 }, async (t) => {
    const lottie = await renderLottie('mix-lottie', 72, { fade_out_ms: 150 });
    const sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample-mix'));
    await stageTemplate({ key: 'timeline', targetDir: path.join(media.mediaRoot, 'mix', 'timeline'), durationS: Number(framesToSeconds(50)), media: { 'logo.png': sample.logo } });
    const submitted = await api.request('POST', '/renders', {
      body: {
        id: 'mix-timeline', composition_dir: 'mix/timeline', output: 'renders/mix-timeline/scene.mp4', quality: 'high', video_bitrate: '20M',
        variables: { year: '1854', label: 'Safety brake', fade_in_ms: 150, fade_out_ms: 0 },
      },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const timeline = await waitFor(async () => {
      const response = await api.request('GET', '/renders/mix-timeline');
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);
    assert.equal(timeline.status, 'done', JSON.stringify(timeline));
    await makeNarration(path.join(media.mediaRoot, 'mix', 'narration.wav'), 3.9);

    const assembly = await api.request('POST', '/assemblies', {
      body: { id: 'mix-final', scenes: [{ path: lottie.done.output, frames: 72 }, { path: timeline.output, frames: 50 }], narration: 'mix/narration.wav', output: 'renders/mix-final/final.mp4' },
    });
    assert.equal(assembly.status, 202, JSON.stringify(assembly.body));
    const done = await waitFor(async () => {
      const response = await api.request('GET', '/assemblies/mix-final');
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 170_000);
    assert.equal(done.status, 'done', JSON.stringify(done));
    t.diagnostic(`assembly: ${JSON.stringify({ frames: done.frames, duration_ms: done.duration_ms, video: done.video })}`);
    assert.equal(done.frames, 122);
    assert.equal(await countFrames(path.join(media.mediaRoot, done.output)), 122);
    // The lottie part of the final still shows the ramp: mid-scene grey at frame 36 (animation frame 30).
    const lumas = await cropLuma(path.join(media.mediaRoot, done.output), CENTRE.full);
    assert.ok(Math.abs(frameFromLuma(lumas[36]) - 30) <= 2, `frame 36 shows animation frame ${frameFromLuma(lumas[36]).toFixed(1)}`);
  });
});
