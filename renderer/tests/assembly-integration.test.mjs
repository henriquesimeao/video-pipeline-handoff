import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { MUSIC_HZ, bandLevelDb, makeMusic, makeNarration, makeScenes, topLevelBoxes } from './support/media-fixtures.mjs';

/**
 * Real FFmpeg (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const FRAME_MS = 1000 / 30;

async function probe(args) {
  const result = await runProcess(['ffprobe'], ['-v', 'error', ...args], { timeoutMs: 60_000, stdoutLimit: 4 * 1024 * 1024 });
  assert.equal(result.code, 0, result.tail.join('\n'));

  return result.stdout;
}

describe('real assembly', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  it('concatenates, mixes, ducks, normalises and encodes for delivery', { timeout: 300_000 }, async (t) => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands, renderTimeoutMs: 280_000 });
    try {
      const sceneDir = path.join(media.mediaRoot, 'renders', 'v1', 'scenes');
      await makeScenes(sceneDir);
      await makeNarration(path.join(media.mediaRoot, 'videos', 'v1', 'narration.wav'));
      await makeMusic(path.join(media.mediaRoot, 'music', 'm1.mp3'));

      const started = Date.now();
      const submitted = await api.request('POST', '/assemblies', {
        body: {
          id: 'it-assembly',
          scenes: ['renders/v1/scenes/scene-1.mp4', 'renders/v1/scenes/scene-2.mp4', 'renders/v1/scenes/scene-3.mp4'],
          narration: 'videos/v1/narration.wav',
          music: 'music/m1.mp3',
          output: 'renders/v1/final.mp4',
        },
      });
      assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
      const done = await waitFor(async () => {
        const response = await api.request('GET', '/assemblies/it-assembly');
        return ['done', 'failed'].includes(response.body.status) ? response.body : null;
      }, 280_000);
      assert.equal(done.status, 'done', JSON.stringify(done, null, 2));
      t.diagnostic(`assembly time: ${((Date.now() - started) / 1000).toFixed(1)} s`);
      t.diagnostic(`status: ${JSON.stringify({ ...done, log_tail: undefined })}`);

      const file = path.join(media.mediaRoot, done.output);
      assert.equal(done.output, 'renders/v1/final.mp4');
      assert.ok(Math.abs(done.duration_ms - 6000) <= FRAME_MS, `duration ${done.duration_ms}`);
      assert.deepEqual(done.video, { codec: 'h264', profile: 'High', width: 1920, height: 1080, fps: 30, gop: 15 });

      // Plays: decodes from start to end without an error.
      const decode = await runProcess(['ffmpeg'], ['-v', 'error', '-i', file, '-f', 'null', '-'], { timeoutMs: 60_000 });
      assert.equal(decode.code, 0);
      assert.deepEqual(decode.tail, []);

      const streams = JSON.parse(await probe(['-show_entries', 'stream=codec_type,codec_name,profile,pix_fmt,sample_rate,channels,bit_rate,duration,r_frame_rate:format=duration', '-of', 'json', file]));
      t.diagnostic(`ffprobe: ${JSON.stringify(streams)}`);
      const videoStream = streams.streams.find((stream) => stream.codec_type === 'video');
      const audioStream = streams.streams.find((stream) => stream.codec_type === 'audio');
      assert.equal(videoStream.pix_fmt, 'yuv420p');
      assert.equal(videoStream.r_frame_rate, '30/1');
      assert.equal(audioStream.codec_name, 'aac');
      assert.equal(audioStream.profile, 'LC');
      assert.equal(audioStream.sample_rate, '48000');
      assert.equal(audioStream.channels, 2);
      for (const duration of [streams.format.duration, videoStream.duration, audioStream.duration]) {
        assert.ok(Math.abs(Number(duration) * 1000 - 6000) <= FRAME_MS + 1, `stream duration ${duration}`);
      }

      // A key frame every 15 frames, nothing else; the x264 settings say closed GOP, keyint 15, no scene cut.
      const frames = (await probe(['-select_streams', 'v:0', '-show_entries', 'frame=key_frame,pict_type', '-of', 'csv=p=0', file]))
        .trim().split('\n').map((line) => line.split(','));
      assert.equal(frames.length, 180);
      frames.forEach(([key], index) => assert.equal(key === '1', index % 15 === 0, `frame ${index} key=${key}`));
      const header = (await readFile(file)).toString('latin1');
      const x264 = /x264 - core [^\u0000]*/.exec(header)?.[0] ?? '';
      t.diagnostic(`x264: ${x264.slice(x264.indexOf('options:'))}`);
      // keyint_min is capped by x264 at keyint/2+1; with scenecut=0 no key frame is inserted between GOPs anyway.
      for (const option of ['open_gop=0', 'keyint=15', 'scenecut=0', 'bframes=2', 'cabac=1']) {
        assert.ok(x264.split(' ').includes(option), `x264 option ${option}`);
      }

      // faststart: moov before mdat.
      const boxes = await topLevelBoxes(file);
      t.diagnostic(`boxes: ${boxes.join(' ')}`);
      assert.ok(boxes.indexOf('moov') !== -1 && boxes.indexOf('moov') < boxes.indexOf('mdat'));

      // Loudness, reported and measured independently.
      assert.ok(Math.abs(done.loudness.integrated - -14) <= 1, `integrated ${done.loudness.integrated}`);
      assert.ok(done.loudness.true_peak <= -1, `true peak ${done.loudness.true_peak}`);
      const measured = await runProcess(['ffmpeg'], ['-hide_banner', '-nostats', '-i', file, '-map', '0:a:0', '-af', 'ebur128=peak=true:framelog=quiet', '-f', 'null', '-'], { timeoutMs: 60_000 });
      const summary = measured.tail.join('\n');
      t.diagnostic(`ebur128: ${summary.slice(summary.indexOf('Summary'))}`);

      // Ducking: the music band is louder in the gap than under the narration.
      const under = await bandLevelDb(file, MUSIC_HZ, 1.0, 1.9);
      const gap = await bandLevelDb(file, MUSIC_HZ, 2.6, 2.95);
      t.diagnostic(`music band: ${under.toFixed(1)} dB under narration, ${gap.toFixed(1)} dB in the gap`);
      assert.ok(gap > under + 6, `music under narration ${under} dB, in the gap ${gap} dB`);
    } finally {
      await api.close();
      await media.cleanup();
    }
  });

  it('holds −14 LUFS and the −1 dBTP ceiling with a peaky, speech-like narration', { timeout: 300_000 }, async (t) => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands, renderTimeoutMs: 280_000 });
    try {
      await makeScenes(path.join(media.mediaRoot, 'renders', 'v3'), { scenes: 2, sceneSeconds: 3 });
      await makeNarration(path.join(media.mediaRoot, 'renders', 'v3', 'narration.wav'), 6, { peaky: true });
      await makeMusic(path.join(media.mediaRoot, 'renders', 'v3', 'music.mp3'));
      await api.request('POST', '/assemblies', {
        body: { id: 'it-peaky', scenes: ['renders/v3/scene-1.mp4', 'renders/v3/scene-2.mp4'], narration: 'renders/v3/narration.wav', music: 'renders/v3/music.mp3', output: 'renders/v3/final.mp4' },
      });
      const done = await waitFor(async () => {
        const response = await api.request('GET', '/assemblies/it-peaky');
        return ['done', 'failed'].includes(response.body.status) ? response.body : null;
      }, 280_000);
      assert.equal(done.status, 'done', JSON.stringify(done));
      t.diagnostic(`peaky narration: ${JSON.stringify(done.loudness)}`);
      assert.ok(Math.abs(done.loudness.integrated - -14) <= 1, `integrated ${done.loudness.integrated}`);
      assert.ok(done.loudness.true_peak <= -1, `true peak ${done.loudness.true_peak}`);
    } finally {
      await api.close();
      await media.cleanup();
    }
  });

  it('refuses scenes of different sizes at submit', { timeout: 120_000 }, async () => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands });
    try {
      const dir = path.join(media.mediaRoot, 'renders', 'v2');
      await makeScenes(dir, { scenes: 1, sceneSeconds: 1 });
      await makeScenes(dir, { scenes: 1, sceneSeconds: 1, size: '1080x1920', prefix: 'portrait' });
      await makeNarration(path.join(dir, 'narration.wav'), 2);
      const response = await api.request('POST', '/assemblies', {
        body: { id: 'it-mismatch', scenes: ['renders/v2/scene-1.mp4', 'renders/v2/portrait-1.mp4'], narration: 'renders/v2/narration.wav', output: 'renders/v2/final.mp4' },
      });
      assert.equal(response.status, 422, JSON.stringify(response.body));
      assert.equal(response.body.error.code, 'scene_mismatch');
      assert.equal((await api.request('GET', '/assemblies/it-mismatch')).status, 404);
    } finally {
      await api.close();
      await media.cleanup();
    }
  });
});
