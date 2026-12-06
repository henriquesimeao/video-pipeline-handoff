import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { describe, it } from 'node:test';
import { runProcess } from '../lib/process.mjs';
import { sceneTimeline } from '../lib/scene-timing.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import {
  MUSIC_HZ, NARRATION_HZ, bandLevelDb, countFrames, frameChroma, makeMusic, makeNarration, makeScenes, runLengths, topLevelBoxes,
} from './support/media-fixtures.mjs';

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

/** Submits an assembly and waits until it is done or failed. */
async function assemble(api, body, timeoutMs = 280_000) {
  const submitted = await api.request('POST', '/assemblies', { body });
  assert.equal(submitted.status, 202, JSON.stringify(submitted.body));

  return waitFor(async () => {
    const response = await api.request('GET', `/assemblies/${body.id}`);
    return ['done', 'failed'].includes(response.body.status) ? response.body : null;
  }, timeoutMs);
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

      // Ducking (decision 68, M5): in the gap the music sits at music_gain_db (−18 dB) relative to the narration;
      // under the narration it is reduced by about duck.reduction_db (18 dB) more.
      const under = await bandLevelDb(file, MUSIC_HZ, 1.0, 1.9);
      const gap = await bandLevelDb(file, MUSIC_HZ, 2.6, 2.95);
      const voice = await bandLevelDb(file, NARRATION_HZ, 1.0, 1.9);
      t.diagnostic(`levels: narration ${voice.toFixed(1)} dB; music ${under.toFixed(1)} dB under narration, ${gap.toFixed(1)} dB in the gap; `
        + `reduction ${(gap - under).toFixed(1)} dB, gap vs narration ${(gap - voice).toFixed(1)} dB; music_gain_db applied ${done.music_gain_db}`);
      assert.ok(gap - under >= 12 && gap - under <= 24, `reduction under speech ${gap - under} dB (12–24)`);
      assert.ok(Math.abs(gap - voice - -18) <= 3, `music in the gap ${gap - voice} dB relative to the narration (−18 ± 3)`);
      assert.equal(done.loudness.normalization_type, 'linear');
      assert.deepEqual(done.warnings, []);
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

  it('assembles without music, and with music longer than the video (no loop)', { timeout: 300_000 }, async (t) => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands, renderTimeoutMs: 280_000 });
    try {
      const dir = path.join(media.mediaRoot, 'renders', 'v4');
      await makeScenes(dir, { scenes: 2, sceneSeconds: 3, size: '640x360' });
      await makeNarration(path.join(dir, 'narration.wav'));
      await makeMusic(path.join(dir, 'music-10s.mp3'), 10);
      const scenes = ['renders/v4/scene-1.mp4', 'renders/v4/scene-2.mp4'];

      const plain = await assemble(api, { id: 'it-plain', scenes, narration: 'renders/v4/narration.wav', output: 'renders/v4/plain.mp4' });
      assert.equal(plain.status, 'done', JSON.stringify(plain));
      t.diagnostic(`no music: ${JSON.stringify({ frames: plain.frames, duration_ms: plain.duration_ms, loudness: plain.loudness, music_gain_db: plain.music_gain_db })}`);
      assert.equal(plain.frames, 180);
      assert.equal(plain.music_gain_db, null);
      assert.ok(Math.abs(plain.loudness.integrated - -14) <= 1);
      assert.ok(plain.loudness.true_peak <= -1);
      // No music anywhere: the music band is silent in the gap.
      assert.ok(await bandLevelDb(path.join(media.mediaRoot, plain.output), MUSIC_HZ, 2.6, 2.95) < -70);

      const long = await assemble(api, { id: 'it-long-music', scenes, narration: 'renders/v4/narration.wav', music: 'renders/v4/music-10s.mp3', output: 'renders/v4/long.mp4' });
      assert.equal(long.status, 'done', JSON.stringify(long));
      t.diagnostic(`music 10 s over 6 s: ${JSON.stringify({ frames: long.frames, duration_ms: long.duration_ms, loudness: long.loudness, music_gain_db: long.music_gain_db })}`);
      assert.equal(long.frames, 180);
      assert.equal(long.duration_ms, 6000);
      assert.ok(Math.abs(long.loudness.integrated - -14) <= 1);
      assert.ok(await bandLevelDb(path.join(media.mediaRoot, long.output), MUSIC_HZ, 2.6, 2.95) > -60, 'music present in the gap');
      assert.ok(!long.log_tail.some((line) => line.startsWith('[music-loop]')), 'no loop unit for a track longer than the video');
    } finally {
      await api.close();
      await media.cleanup();
    }
  });

  it('refuses at submit: music under 1 s, music needing more than 1000 loops, a narration longer than the video; pads a shorter one', { timeout: 300_000 }, async () => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands, renderTimeoutMs: 280_000 });
    try {
      const dir = path.join(media.mediaRoot, 'renders', 'v5');
      await makeScenes(dir, { scenes: 2, sceneSeconds: 3, size: '640x360' });
      // One long, tiny scene: 1100 s of video for a ~1 s track (MP3 padding may add a few ms) with no crossfade
      // needs more than 1000 loops.
      await makeScenes(dir, { scenes: 1, sceneSeconds: 1100, size: '64x36', prefix: 'long' });
      await makeNarration(path.join(dir, 'narration.wav'));
      await makeNarration(path.join(dir, 'narration-long.wav'), 6.5);
      await makeNarration(path.join(dir, 'narration-short.wav'), 4);
      await makeMusic(path.join(dir, 'tiny.mp3'), 0.5);
      await makeMusic(path.join(dir, 'one.mp3'), 1);
      const scenes = ['renders/v5/scene-1.mp4', 'renders/v5/scene-2.mp4'];
      const refused = async (body, code) => {
        const response = await api.request('POST', '/assemblies', { body });
        assert.equal(response.status, 422, JSON.stringify(response.body));
        assert.equal(response.body.error.code, code, JSON.stringify(response.body));
        return response.body.error.message;
      };

      assert.match(await refused({ id: 'it-tiny', scenes, narration: 'renders/v5/narration.wav', music: 'renders/v5/tiny.mp3', output: 'renders/v5/a.mp4' }, 'music_too_short'), /at least 1 s/);
      assert.match(await refused({ id: 'it-loops', scenes: ['renders/v5/long-1.mp4'], narration: 'renders/v5/narration.wav', music: 'renders/v5/one.mp3', music_crossfade_ms: 0, output: 'renders/v5/b.mp4' }, 'music_too_short'), /at most 1000/);
      assert.match(await refused({ id: 'it-narr-long', scenes, narration: 'renders/v5/narration-long.wav', output: 'renders/v5/c.mp4' }, 'narration_longer_than_video'), /^narration is 6500 ms, the scenes are 6000 ms/);

      const padded = await assemble(api, { id: 'it-narr-short', scenes, narration: 'renders/v5/narration-short.wav', output: 'renders/v5/d.mp4' });
      assert.equal(padded.status, 'done', JSON.stringify(padded));
      assert.deepEqual([padded.narration_ms, padded.padded_ms, padded.trimmed_ms, padded.duration_ms], [4000, 2000, 0, 6000]);
    } finally {
      await api.close();
      await media.cleanup();
    }
  });

  it('assembles 50 scenes of fractional lengths: frames add up, every cut on its frame, narration ends where expected', { timeout: 600_000 }, async (t) => {
    const media = await makeMediaRoot();
    const api = await startService(media, { commands: realCommands, renderTimeoutMs: 580_000 });
    try {
      // Fractional audio lengths (ms with decimals, as alignment durations can be), 300 ms between scenes and
      // 700 ms every 9th scene (section change), 700 ms trailing pause.
      const durationsMs = Array.from({ length: 50 }, (_, index) => 600 + ((index * 7919) % 830) + 0.37 * index);
      const pausesBeforeMs = durationsMs.map((_, index) => (index === 0 ? 0 : index % 9 === 0 ? 700 : 300));
      const timeline = sceneTimeline({ durationsMs, pausesBeforeMs, trailingMs: 700 });
      const frames = timeline.scenes.map((scene) => scene.frames);
      const dir = path.join(media.mediaRoot, 'renders', 'v50');
      const started = Date.now();
      await makeScenes(dir, { frames, size: '320x180', colours: ['0xb91c1c', '0x1e40af'] });
      const windows = timeline.scenes.map((scene) => [scene.speechStartMs / 1000, scene.speechEndMs / 1000]);
      await makeNarration(path.join(dir, 'narration.wav'), timeline.narrationMs / 1000, { windows });
      t.diagnostic(`fixtures: ${((Date.now() - started) / 1000).toFixed(1)} s; ${frames.length} scenes, ${timeline.totalFrames} frames, `
        + `narration ${timeline.narrationMs.toFixed(1)} ms, video ${timeline.videoMs.toFixed(1)} ms`);

      const assembling = Date.now();
      const done = await assemble(api, {
        id: 'it-50',
        scenes: frames.map((count, index) => ({ path: `renders/v50/scene-${index + 1}.mp4`, frames: count })),
        narration: 'renders/v50/narration.wav',
        output: 'renders/v50/final.mp4',
      }, 580_000);
      assert.equal(done.status, 'done', JSON.stringify(done));
      t.diagnostic(`assembly: ${((Date.now() - assembling) / 1000).toFixed(1)} s; ${JSON.stringify({ frames: done.frames, duration_ms: done.duration_ms, narration_ms: done.narration_ms, padded_ms: done.padded_ms, loudness: done.loudness })}`);

      const file = path.join(media.mediaRoot, done.output);
      assert.equal(done.frames, timeline.totalFrames);
      assert.equal(await countFrames(file), timeline.totalFrames, 'decoded frames = sum of the scenes');
      assert.equal(done.duration_ms, Math.round(timeline.videoMs));
      // Scenes alternate red/blue: the runs of frame colours are exactly the scene frame counts.
      assert.deepEqual(runLengths(await frameChroma(file), 150), frames);
      // Narration: WAV length as planned (±1 ms), padded by the trailing pause, and the voice ends where planned.
      assert.ok(Math.abs(done.narration_ms - timeline.narrationMs) <= 1, `narration ${done.narration_ms} ms`);
      assert.ok(Math.abs(done.padded_ms - (timeline.videoMs - timeline.narrationMs)) <= 2, `padded ${done.padded_ms} ms`);
      const endS = timeline.narrationMs / 1000;
      const before = await bandLevelDb(file, NARRATION_HZ, endS - 0.25, endS - 0.05);
      const after = await bandLevelDb(file, NARRATION_HZ, endS + 0.15, timeline.videoMs / 1000 - 0.05);
      t.diagnostic(`voice band: ${before.toFixed(1)} dB just before the planned end, ${after.toFixed(1)} dB after it`);
      assert.ok(before > after + 30, `voice before the end ${before} dB, after ${after} dB`);
    } finally {
      await api.close();
      await media.cleanup();
    }
  });
});
