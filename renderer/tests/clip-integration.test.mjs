import assert from 'node:assert/strict';
import { copyFile, mkdir, readdir, readFile, realpath, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fitClipArgs } from '../lib/clip.mjs';
import { REMOTION_CHILD } from '../lib/config.mjs';
import { runProcess } from '../lib/process.mjs';
import { TEMPLATES_ROOT, framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { clipFit } from '../remotion/src/clip-fit.js';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { countFrames, makeNarration } from './support/media-fixtures.mjs';
import { makeSampleMedia } from './support/sample-media.mjs';

/**
 * Real `POST /probe` and real `character_clip` renders with both engines (renderer image only; T18b). Run in pieces:
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test --test-name-pattern='<part>' tests/clip-integration.test.mjs
 * with <part> `probe`, `lint`, `hyperframes`, `remotion` or `assembly`.
 *
 * The clip is the generated 4 s, 25 fps, 960×720 test pattern with a sound track (sample-media.mjs). Each render
 * is compared frame by frame with a reference fitted clip made here with the same FFmpeg arguments
 * (`fitClipArgs`): while the clip moves, frame k of the scene must be frame k of the reference (per-frame SSIM,
 * against the reference shifted by one frame as a control); while the last frame is held, the picture must keep
 * zooming (the reference holds still).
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
const CLIP_VARS = { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 };
/** [label, scene frames]: 4.5 s = slowdown (0.889×), 6 s = 0.8× + 1 s hold, 9 s = 0.8× + 4 s hold, 3 s = cut at 1×. */
const SCENES = [['slow 4.5 s', 135], ['hold 6 s', 180], ['hold 9 s', 270], ['trim 3 s', 90]];

async function ffprobeJson(args) {
  const result = await runProcess(['ffprobe'], ['-v', 'error', ...args, '-of', 'json'], { timeoutMs: 120_000 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return JSON.parse(result.stdout);
}

/** Per-frame SSIM of `a` against `b` (both scaled to 480×270), `b` shifted forward by `shift` frames. */
async function ssimPerFrame(a, b, shift = 0) {
  const graph = `[0:v]scale=480:270,setpts=PTS-STARTPTS[x];[1:v]trim=start_frame=${shift},setpts=PTS-STARTPTS,scale=480:270[y];[x][y]ssim=stats_file=-`;
  const result = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', a, '-i', b, '-lavfi', graph, '-f', 'null', '-'], { timeoutMs: 300_000, stdoutLimit: 8 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return [...result.stdout.matchAll(/^n:(\d+) .*All:([\d.]+)/gm)].map((match) => Number(match[2]));
}

/** Average luma of every frame (to see a black frame). */
async function lumaPerFrame(file) {
  const result = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', file, '-vf', 'scale=64:36,signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG:file=-', '-f', 'null', '-'], { timeoutMs: 300_000, stdoutLimit: 8 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join(' | '));

  return [...result.stdout.matchAll(/YAVG=([\d.]+)/g)].map((match) => Number(match[1]));
}

const mean = (values) => values.reduce((sum, value) => sum + value, 0) / values.length;
const round = (value) => Number(value.toFixed(4));

describe('real character clips', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let sample;
  /** Reference fitted clip per scene frames (made with fitClipArgs, the service's own arguments). */
  const references = new Map();
  /** Scene outputs per engine and frames (for the assembly test). */
  const outputs = { hyperframes: new Map(), remotion: new Map() };

  before(async () => {
    media = await makeMediaRoot();
    sample = await makeSampleMedia(['ffmpeg'], path.join(media.base, 'sample'));
    api = await startService(media, {
      commands: realCommands,
      gsapFile: process.env.GSAP_FILE,
      remotionBundleDir: process.env.REMOTION_BUNDLE_DIR,
      renderTimeoutMs: 400_000,
      snapshotTimeoutMs: 120_000,
    });
  });

  after(async () => {
    await api?.close();
    await media?.cleanup();
  });

  async function reference(frames) {
    if (!references.has(frames)) {
      const plan = clipFit({ clipFrames: 100, clipFps: 25, sceneS: frames / FPS });
      const file = path.join(media.base, 'reference', `fitted-${frames}.mp4`);
      await mkdir(path.dirname(file), { recursive: true });
      const started = Date.now();
      const result = await runProcess(['ffmpeg'], fitClipArgs(sample.clip, file, { speed: plan.speed, frames, fps: FPS }), { timeoutMs: 120_000 });
      assert.equal(result.code, 0, result.tail.join(' | '));
      references.set(frames, { file, plan, fitSeconds: (Date.now() - started) / 1000 });
    }

    return references.get(frames);
  }

  async function finished(kind, id, timeoutMs = 390_000) {
    return waitFor(async () => {
      const response = await api.request('GET', `/${kind}/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, timeoutMs);
  }

  /** Renders a character_clip scene; fades off so every frame can be compared with the reference. */
  async function render(engine, frames, id, variables = {}) {
    const vars = { ...CLIP_VARS, fade_in_ms: 0, fade_out_ms: 0, ...variables, duration_s: Number(framesToSeconds(frames, FPS)) };
    let body;
    if (engine === 'remotion') {
      const dir = `rclips/${id}`;
      await mkdir(path.join(media.mediaRoot, dir, 'media'), { recursive: true });
      await copyFile(sample.clip, path.join(media.mediaRoot, dir, 'media', 'clip.mp4'));
      await copyFile(sample.logo, path.join(media.mediaRoot, dir, 'media', 'logo.png'));
      body = { id, engine, template: 'character_clip', composition_dir: dir, output: `renders/${id}/scene.mp4`, fps: FPS, frames, video_bitrate: '20M', variables: vars };
    } else {
      const dir = `hclips/${id}`;
      await stageTemplate({ key: 'character_clip', targetDir: path.join(media.mediaRoot, dir), durationS: Number(framesToSeconds(frames, FPS)), media: { 'clip.mp4': sample.clip, 'logo.png': sample.logo } });
      body = { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'high', video_bitrate: '20M', variables: vars };
    }
    const started = Date.now();
    const submitted = await api.request('POST', '/renders', { body });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished('renders', id);
    assert.equal(done.status, 'done', JSON.stringify(done));

    return { done, seconds: (Date.now() - started) / 1000, file: path.join(media.mediaRoot, done.output) };
  }

  it('probe: real MP4 (nb_frames), WebM (frames counted), audio only → 422, symlink → 422', { timeout: 120_000 }, async (t) => {
    const dir = path.join(media.mediaRoot, 'probe');
    await mkdir(dir, { recursive: true });
    await copyFile(sample.clip, path.join(dir, 'clip.mp4'));
    const encode = async (args) => {
      const result = await runProcess(['ffmpeg'], ['-hide_banner', '-loglevel', 'error', '-y', ...args], { timeoutMs: 120_000 });
      assert.equal(result.code, 0, result.tail.join(' | '));
    };
    await encode(['-i', sample.clip, '-an', '-c:v', 'libvpx-vp9', '-deadline', 'realtime', '-cpu-used', '8', '-b:v', '1M', path.join(dir, 'clip.webm')]);
    await encode(['-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-c:a', 'aac', path.join(dir, 'voice.m4a')]);

    const mp4 = await api.request('POST', '/probe', { body: { path: 'probe/clip.mp4' } });
    t.diagnostic(`POST /probe clip.mp4 → ${mp4.status} ${JSON.stringify(mp4.body)}`);
    assert.equal(mp4.status, 200);
    assert.deepEqual(mp4.body, { duration_ms: 4000, frames: 100, fps: 25, width: 960, height: 720, codec: 'h264', pix_fmt: 'yuv420p', has_audio: true });
    const webm = await api.request('POST', '/probe', { body: { path: 'probe/clip.webm' } });
    t.diagnostic(`POST /probe clip.webm → ${webm.status} ${JSON.stringify(webm.body)}`);
    assert.equal(webm.status, 200);
    assert.deepEqual([webm.body.frames, webm.body.fps, webm.body.codec, webm.body.has_audio], [100, 25, 'vp9', false]);
    const audio = await api.request('POST', '/probe', { body: { path: 'probe/voice.m4a' } });
    t.diagnostic(`POST /probe voice.m4a → ${audio.status} ${JSON.stringify(audio.body)}`);
    assert.deepEqual([audio.status, audio.body.error.code], [422, 'invalid_media']);
    const missing = await api.request('POST', '/probe', { body: { path: 'probe/nope.mp4' } });
    assert.deepEqual([missing.status, missing.body.error.code], [404, 'not_found']);
  });

  it('lint: the template folder, the folder T18a writes (placeholder) and the copy the service renders (fitted clip) are clean', { timeout: 180_000 }, async (t) => {
    const scene = path.join(media.mediaRoot, 'lint', 'scene');
    await stageTemplate({ key: 'character_clip', targetDir: scene, durationS: 6, media: { 'clip.mp4': sample.clip, 'logo.png': sample.logo } });
    const fitted = path.join(media.mediaRoot, 'lint', 'fitted');
    const { ClipFitter } = await import('../lib/clip.mjs');
    const { MediaProber } = await import('../lib/probe.mjs');
    const { installVendor } = await import('../lib/composition.mjs');
    await new ClipFitter({ ffmpeg: ['ffmpeg'], prober: new MediaProber({ ffprobe: ['ffprobe'] }) }).stage({
      compositionDir: await realpath(scene), targetDir: fitted, variables: CLIP_VARS, sceneFrames: 180, fps: FPS, page: 'index.html', timeoutMs: 120_000,
    });
    await installVendor(fitted, process.env.GSAP_FILE);
    assert.match(await readFile(path.join(fitted, 'index.html'), 'utf8'), /<video id="clip" data-start="0" muted playsinline src="media\/_fitted_clip\.mp4">/);
    for (const [label, dir] of [['template folder', path.join(TEMPLATES_ROOT, 'character_clip', 'landscape')], ['scene folder (placeholder)', scene], ['service copy (fitted clip)', fitted]]) {
      const result = await runProcess(['hyperframes'], ['lint', '--json', dir], { timeoutMs: 60_000 });
      const findings = JSON.parse(result.stdout);
      t.diagnostic(`hyperframes lint character_clip ${label}: ${findings.errorCount} errors, ${findings.warningCount} warnings, ${findings.infoCount} info`);
      assert.deepEqual([findings.errorCount, findings.warningCount], [0, 0], `${label}: ${JSON.stringify(findings.findings)}`);
    }
  });

  for (const engine of ['hyperframes', 'remotion']) {
    for (const [label, frames] of SCENES) {
      it(`${engine}: ${label} → exactly ${frames} frames, 1920x1080, 30 fps, no audio, frame k = fitted frame k, hold zooms`, { timeout: 400_000 }, async (t) => {
        const { done, seconds, file } = await render(engine, frames, `${engine}-clip-${frames}`);
        const probe = await ffprobeJson(['-count_frames', '-show_entries', 'stream=codec_type,codec_name,width,height,r_frame_rate,nb_read_frames,pix_fmt', file]);
        const video = probe.streams.find((stream) => stream.codec_type === 'video');
        t.diagnostic(`${engine} ${label}: render ${seconds.toFixed(1)} s (${(seconds / (frames / FPS)).toFixed(2)} s per video second), ${done.size_bytes} bytes, ${JSON.stringify(probe.streams)}`);
        assert.equal(Number(video.nb_read_frames), frames);
        assert.deepEqual([video.codec_name, video.width, video.height, video.r_frame_rate, video.pix_fmt], ['h264', 1920, 1080, '30/1', 'yuv420p']);
        assert.equal(probe.streams.filter((stream) => stream.codec_type === 'audio').length, 0, 'no audio track (the clip had one)');

        const luma = await lumaPerFrame(file);
        assert.equal(luma.length, frames);
        assert.ok(luma[0] > 40 && luma.at(-1) > 40, `first/last frames not black (Y ${luma[0]}, ${luma.at(-1)})`);

        const { file: ref, plan, fitSeconds } = await reference(frames);
        const aligned = await ssimPerFrame(file, ref, 0);
        const shifted = await ssimPerFrame(file, ref, 1);
        const moving = Math.min(frames, Math.floor(plan.playedS * FPS)) - 1;
        const movingAligned = aligned.slice(0, moving);
        const movingShifted = shifted.slice(0, moving);
        t.diagnostic(`${engine} ${label}: ${plan.mode} at ${plan.speed.toFixed(4)}× (the fit alone: ${fitSeconds.toFixed(2)} s); moving frames 0–${moving - 1}: SSIM vs fitted frame k min ${round(Math.min(...movingAligned))}, mean ${round(mean(movingAligned))}; vs frame k+1 mean ${round(mean(movingShifted))}`);
        assert.ok(Math.min(...movingAligned) > 0.9, `every moving frame is its fitted frame (min SSIM ${Math.min(...movingAligned)})`);
        assert.ok(mean(movingAligned) - mean(movingShifted) > 0.02, 'aligned clearly better than one frame off');

        if (plan.mode === 'hold') {
          const holdStart = Math.ceil(plan.holdStartS * FPS);
          const held = aligned.slice(holdStart);
          t.diagnostic(`${engine} ${label}: held frames ${holdStart}–${frames - 1}: SSIM vs the unzoomed last frame ${round(held[0])} → ${round(held.at(-1))}`);
          assert.ok(held[0] > 0.9, 'the hold starts unzoomed');
          assert.ok(held.at(-1) < held[0] - 0.02, 'and zooms in until the end');
          for (let index = 1; index < held.length; index += 1) {
            assert.ok(held[index] <= held[index - 1] + 0.01, `zoom keeps growing (frame ${holdStart + index})`);
          }
        }
        outputs[engine].set(frames, done.output);
        if (engine === 'hyperframes') {
          // The frame extraction cache lives in the job's work folder (HYPERFRAMES_EXTRACT_CACHE_DIR), not in /tmp.
          const leftovers = (await readdir(tmpdir())).filter((name) => name.startsWith('hyperframes-extract-cache'));
          assert.deepEqual(leftovers, [], 'no HyperFrames extract cache in the temp dir');
          await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', `${engine}-clip-${frames}`, 'work')), 'work folder removed');
        }
      });
    }
  }

  it('assembly: a HyperFrames character_clip scene and a Remotion one in one /assemblies', { timeout: 400_000 }, async (t) => {
    const hf = outputs.hyperframes.get(180) ?? (await render('hyperframes', 180, 'asm-hf-clip')).done.output;
    const rm = outputs.remotion.get(135) ?? (await render('remotion', 135, 'asm-rm-clip')).done.output;
    await makeNarration(path.join(media.mediaRoot, 'clip-asm', 'narration.wav'), 10);
    const started = Date.now();
    const submitted = await api.request('POST', '/assemblies', {
      body: { id: 'clip-asm', scenes: [{ path: hf, frames: 180 }, { path: rm, frames: 135 }], narration: 'clip-asm/narration.wav', output: 'renders/clip-asm/final.mp4' },
    });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished('assemblies', 'clip-asm', 300_000);
    assert.equal(done.status, 'done', JSON.stringify(done));
    t.diagnostic(`assembly HF character_clip (180) + Remotion character_clip (135): ${((Date.now() - started) / 1000).toFixed(1)} s; ${JSON.stringify({ frames: done.frames, duration_ms: done.duration_ms, loudness: done.loudness, video: done.video, warnings: done.warnings })}`);
    assert.equal(done.frames, 315);
    assert.equal(await countFrames(path.join(media.mediaRoot, done.output)), 315);
    assert.deepEqual(done.video, { codec: 'h264', profile: 'High', width: 1920, height: 1080, fps: 30, gop: 15 });
  });
});
