import assert from 'node:assert/strict';
import { mkdir, readFile, readdir, rm, stat, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { makeMediaRoot, readCalls, startService, statusFile, waitFor } from './support/helpers.mjs';

/**
 * `POST /assemblies` and `GET /assemblies/{id}` with fake ffmpeg/ffprobe (tests/support/fake-tools.mjs).
 */

const assemblyBody = (id, extra = {}) => ({
  id,
  scenes: ['renders/v/s001.mp4', 'renders/v/s002.mp4', 'renders/v/s003.mp4'],
  narration: 'videos/v/narration.wav',
  output: `renders/v/${id}.mp4`,
  ...extra,
});

async function finished(api, id) {
  return waitFor(async () => {
    const response = await api.request('GET', `/assemblies/${id}`);
    return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
  });
}

async function put(media, relative, content = 'media') {
  const file = path.join(media.mediaRoot, relative);
  await mkdir(path.dirname(file), { recursive: true });
  await writeFile(file, content);

  return file;
}

describe('assemblies API', () => {
  let media;
  let api;
  let callsFile;

  before(async () => {
    media = await makeMediaRoot();
    for (const name of ['s001', 's002', 's003', 'portrait-s004', 'fps25-s005', 'broken-s006', 'notmp4-s007']) {
      await put(media, `renders/v/${name}.mp4`);
    }
    await put(media, 'renders/long/s001.mp4', 'duration=600');
    await put(media, 'renders/v/fps25-6s.mp4', 'duration=6 frames=150');
    await put(media, 'renders/long/s002.mp4', 'duration=600');
    await put(media, 'videos/v/narration.wav');
    await put(media, 'videos/v/noaudio.wav');
    await put(media, 'videos/v/narration-6.1s.wav');
    await put(media, 'videos/v/narration-6.06s.wav');
    await put(media, 'videos/v/narration-5.5s.wav');
    await put(media, 'music/m.mp3');
    await put(media, 'music/loop-2.5s.mp3');
    await put(media, 'music/loop-1s.mp3');
    await put(media, 'music/tiny-0.5s.mp3');
    await put(media, 'music/silent-noaudio.mp3');
  });

  after(() => media.cleanup());

  beforeEach(async () => {
    callsFile = path.join(media.base, `calls-${Date.now()}-${Math.random()}.jsonl`);
    process.env.FAKE_CALLS_FILE = callsFile;
    api = await startService(media);
  });

  afterEach(async () => {
    await api.close();
    for (const name of ['FAKE_CALLS_FILE', 'FAKE_FF_FAIL_ON', 'FAKE_HF_SLEEP_MS', 'FAKE_PID_FILE', 'FAKE_FF_FRAME_DELTA', 'FAKE_MUSIC_LUFS',
      'FAKE_LOUDNORM_TYPE', 'FAKE_EBUR128_I', 'FAKE_EBUR128_PEAK', 'FAKE_FFPROBE_FAIL_ON']) {
      delete process.env[name];
    }
  });

  const ffmpegCalls = async () => (await readCalls(callsFile)).filter((call) => call.tool === 'ffmpeg' && call.args[0] !== '-version');
  const filterOf = (call) => call.args[call.args.indexOf('-filter_complex') + 1];

  it('needs the token', async () => {
    assert.equal((await api.request('POST', '/assemblies', { token: null, body: assemblyBody('a-token') })).status, 401);
    assert.equal((await api.request('GET', '/assemblies/a-token', { token: 'wrong' })).status, 401);
  });

  it('assembles: 202, six FFmpeg steps in order, then done with loudness, warnings and video', async () => {
    const submitted = await api.request('POST', '/assemblies', { body: assemblyBody('a-ok', { music: 'music/m.mp3' }) });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    assert.equal(submitted.body.kind, 'assembly');
    assert.ok(['queued', 'running'].includes(submitted.body.status));
    assert.deepEqual(submitted.body.warnings, []);
    assert.equal(submitted.body.frames, null);

    const done = await finished(api, 'a-ok');
    assert.equal(done.status, 'done', JSON.stringify(done));
    assert.equal(done.output, 'renders/v/a-ok.mp4');
    assert.equal(done.duration_ms, 6000);
    assert.equal(done.frames, 180);
    assert.equal(done.narration_ms, 6000);
    assert.equal(done.padded_ms, 0);
    assert.equal(done.trimmed_ms, 0);
    // Narration -20.5 LUFS, music -10 LUFS, music_gain_db -18 → the track is turned down by 28.5 dB.
    assert.equal(done.music_gain_db, -28.5);
    assert.equal(done.progress, 1);
    assert.ok(done.size_bytes > 0);
    assert.deepEqual(done.loudness, { integrated: -14.1, true_peak: -1.4, lra: 4.8, normalization_type: 'linear' });
    assert.deepEqual(done.warnings, []);
    assert.deepEqual(done.video, { codec: 'h264', profile: 'High', width: 1920, height: 1080, fps: 30, gop: 15 });
    assert.equal(done.error, null);
    assert.equal(done.error_code, null);
    assert.ok(done.log_tail.every((line) => !/^out_time|^progress=/.test(line)), 'progress lines stay out of the tail');
    assert.ok(done.log_tail.includes('[mux] fake ffmpeg: working'));

    const calls = await ffmpegCalls();
    assert.equal(calls.length, 6);
    const [video, narration, music, measure, mux, check] = calls;
    assert.deepEqual(video.args.slice(video.args.indexOf('-f'), video.args.indexOf('-f') + 4), ['-f', 'concat', '-safe', '0']);
    assert.ok(video.args[video.args.indexOf('-i') + 1].endsWith(path.join('renders', '.service', 'a-ok', 'work', 'scenes.ffconcat')));
    assert.ok(!video.args.includes('+faststart'), 'no faststart on the intermediate');
    assert.ok(narration.args.includes('loudnorm=print_format=json'));
    assert.ok(narration.args.includes(path.join(media.mediaRoot, 'videos', 'v', 'narration.wav')));
    assert.ok(music.args.includes(path.join(media.mediaRoot, 'music', 'm.mp3')));
    assert.match(filterOf(measure), /loudnorm=I=-14:TP=-1\.5:LRA=11:print_format=json/);
    assert.match(filterOf(mux), /volume=-28\.5dB\[music\]/);
    // Narration measured at -20.5 LUFS → key +0.5 dB; mix measured → second pass is linear with those values.
    assert.match(filterOf(mux), /level_sc=1\.059254:/);
    assert.match(filterOf(mux), /measured_I=-20\.5:measured_TP=-4\.2:measured_LRA=6\.1:measured_thresh=-31:offset=0\.1:linear=true/);
    assert.equal(mux.args.filter((arg) => arg === '-i').length, 3, 'video, narration, the track (6 s covers 6 s)');
    assert.ok(!mux.args.includes('-stream_loop'));
    assert.ok(check.args.includes('ebur128=peak=true:framelog=quiet'));
    for (const call of await readCalls(callsFile)) {
      call.args.forEach((arg, index) => {
        if (arg === '-i') {
          assert.deepEqual(call.args.slice(index - 2, index), ['-protocol_whitelist', 'file']);
        }
      });
    }

    // The scenes list and the work folder are gone; the final file is in place; status.json has the result.
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'a-ok', 'work')));
    assert.equal(await readFile(path.join(media.mediaRoot, 'renders', 'v', 'a-ok.mp4'), 'utf8'), 'fake mp4 duration=6 frames=180');
    const persisted = JSON.parse(await readFile(statusFile(media, 'a-ok'), 'utf8'));
    assert.equal(persisted.kind, 'assembly');
    assert.deepEqual(persisted.loudness, done.loudness);
    assert.deepEqual(persisted.video, done.video);
    assert.equal(persisted.frames, 180);
  });

  it('loops a short music track: one crossfaded loop unit built once, read with -stream_loop (L5, L6)', async () => {
    await api.request('POST', '/assemblies', { body: assemblyBody('a-loop', { music: 'music/loop-2.5s.mp3', music_crossfade_ms: 1000 }) });
    assert.equal((await finished(api, 'a-loop')).status, 'done');
    const calls = await ffmpegCalls();
    const unit = calls.find((call) => call.args.at(-1).endsWith('music-loop.flac'));
    // 6 s with 2.5 s copies and 1 s overlaps: 4 copies cover it (4 × 2.5 − 3 × 1 = 7 s), the unit has one spare.
    assert.equal(unit.args.filter((arg) => arg === '-i').length, 1);
    assert.match(filterOf(unit), /asplit=5\[m0\]\[m1\]\[m2\]\[m3\]\[m4\]/);
    assert.equal((filterOf(unit).match(/acrossfade=d=1:/g) ?? []).length, 4);
    const mux = calls.find((call) => call.args.includes('aac'));
    assert.equal(mux.args.filter((arg) => arg === '-i').length, 3);
    assert.deepEqual(mux.args.slice(mux.args.indexOf('-stream_loop'), mux.args.indexOf('-stream_loop') + 2), ['-stream_loop', '-1']);
    assert.ok(mux.args.some((arg) => arg.endsWith('music-loop.flac')));
    assert.match(filterOf(mux), /\[2:a\][^;]*apad=whole_dur=6,atrim=duration=6/);
  });

  it('assembles without music: no music input, no ducking', async () => {
    await api.request('POST', '/assemblies', { body: assemblyBody('a-plain') });
    assert.equal((await finished(api, 'a-plain')).status, 'done');
    const mux = (await ffmpegCalls()).find((call) => call.args.includes('-c:a'));
    assert.equal(mux.args.filter((arg) => arg === '-i').length, 2);
    assert.ok(!filterOf(mux).includes('sidechaincompress'));
  });

  it('is idempotent by id (200 with the current status, runs once)', async () => {
    assert.equal((await api.request('POST', '/assemblies', { body: assemblyBody('a-same') })).status, 202);
    await finished(api, 'a-same');
    const again = await api.request('POST', '/assemblies', { body: assemblyBody('a-same', { fps: 25 }) });
    assert.equal(again.status, 200);
    assert.equal(again.body.status, 'done');
    assert.equal((await ffmpegCalls()).length, 5);
  });

  it('keeps renders and assemblies apart: 409 on submit with the other kind, 404 on GET', async () => {
    const render = await api.request('POST', '/renders', { body: { id: 'shared-id', composition_dir: 'compositions/smoke', output: 'renders/shared/video.mp4' } });
    assert.equal(render.status, 202);
    const conflict = await api.request('POST', '/assemblies', { body: assemblyBody('shared-id') });
    assert.equal(conflict.status, 409);
    assert.equal(conflict.body.error.code, 'id_conflict');
    assert.equal((await api.request('GET', '/assemblies/shared-id')).status, 404);

    await api.request('POST', '/assemblies', { body: assemblyBody('a-only') });
    await finished(api, 'a-only');
    assert.equal((await api.request('GET', '/renders/a-only')).status, 404);
    assert.equal((await api.request('POST', '/renders', { body: { id: 'a-only', composition_dir: 'compositions/smoke', output: 'renders/x/video.mp4' } })).status, 409);
  });

  it('refuses at submit scenes that differ in size, frame rate or cannot be read, and queues nothing', async () => {
    for (const [id, scene, code] of [
      ['a-portrait', 'renders/v/portrait-s004.mp4', 'scene_mismatch'],
      ['a-fps', 'renders/v/fps25-s005.mp4', 'scene_mismatch'],
      ['a-broken', 'renders/v/broken-s006.mp4', 'invalid_media'],
      ['a-missing', 'renders/v/s999.mp4', 'not_found'],
    ]) {
      const response = await api.request('POST', '/assemblies', { body: assemblyBody(id, { scenes: ['renders/v/s001.mp4', scene] }) });
      assert.equal(response.status, 422, id);
      assert.equal(response.body.error.code, code, JSON.stringify(response.body));
      assert.equal((await api.request('GET', `/assemblies/${id}`)).status, 404);
    }
    const mismatch = await api.request('POST', '/assemblies', { body: assemblyBody('a-msg', { scenes: ['renders/v/s001.mp4', 'renders/v/portrait-s004.mp4'] }) });
    assert.equal(mismatch.body.error.message, 'scenes[1] is 1080x1920 at 30/1 fps (h264); scenes[0] is 1920x1080 at 30/1 fps (h264): every scene must match');
    assert.deepEqual(await ffmpegCalls(), []);
  });

  it('refuses paths that escape MEDIA_ROOT, also through a symlink', async () => {
    await symlink('/etc', path.join(media.mediaRoot, 'etc-link'));
    for (const body of [
      assemblyBody('a-esc1', { scenes: ['../outside.mp4'] }),
      assemblyBody('a-esc2', { narration: '/etc/passwd.wav' }),
      assemblyBody('a-esc3', { output: '../final.mp4' }),
      assemblyBody('a-esc4', { scenes: ['etc-link/hostname.mp4'] }),
      assemblyBody('a-esc5', { output: 'renders/.service/a-esc5/x.mp4' }),
    ]) {
      const response = await api.request('POST', '/assemblies', { body });
      assert.equal(response.status, 422, JSON.stringify(body));
      assert.ok(['path_escape', 'not_found'].includes(response.body.error.code), JSON.stringify(response.body));
    }
    await rm(path.join(media.mediaRoot, 'etc-link'));
  });

  it('fails a job whose step fails, with the step and the tail, and leaves no output', async () => {
    process.env.FAKE_FF_FAIL_ON = 'ebur128';
    await api.request('POST', '/assemblies', { body: assemblyBody('a-fail') });
    const failed = await finished(api, 'a-fail');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error, 'check: exit 1 — Error: fake ffmpeg failure');
    assert.equal(failed.log_tail.at(-1), '[check] Error: fake ffmpeg failure');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'v', 'a-fail.mp4')));
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'a-fail', 'work')));
  });

  it('checks the inputs again when the job starts', async () => {
    const narration = await put(media, 'videos/later/narration.wav');
    process.env.FAKE_HF_SLEEP_MS = '600';
    const pidFile = path.join(media.base, `pid-${Date.now()}`);
    process.env.FAKE_PID_FILE = pidFile;
    await api.request('POST', '/assemblies', { body: assemblyBody('a-first') });
    assert.equal((await api.request('POST', '/assemblies', { body: assemblyBody('a-second', { narration: 'videos/later/narration.wav' }) })).body.status, 'queued');
    await waitFor(async () => readFile(pidFile, 'utf8').then(Boolean, () => false));
    await rm(narration);

    assert.equal((await finished(api, 'a-first')).status, 'done');
    const second = await finished(api, 'a-second');
    assert.equal(second.status, 'failed');
    assert.equal(second.error, 'narration does not exist: videos/later/narration.wav');
  });

  it('refuses at submit unusable audio: no audio stream, music under 1 s, music needing more than 1000 loops (M2)', async () => {
    for (const [id, extra, code, message] of [
      ['a-noaudio', { narration: 'videos/v/noaudio.wav' }, 'invalid_media', 'narration is not a readable audio file (no audio stream)'],
      ['a-music-noaudio', { music: 'music/silent-noaudio.mp3' }, 'invalid_media', 'music is not a readable audio file (no audio stream)'],
      ['a-tiny', { music: 'music/tiny-0.5s.mp3' }, 'music_too_short', 'music is too short (0.5 s; at least 1 s)'],
      ['a-loops', { scenes: ['renders/long/s001.mp4', 'renders/long/s002.mp4'], music: 'music/loop-1s.mp3', music_crossfade_ms: 0 }, 'music_too_short',
        'music is too short for this video: 1200 loops needed (at most 1000)'],
    ]) {
      const response = await api.request('POST', '/assemblies', { body: assemblyBody(id, extra) });
      assert.equal(response.status, 422, id);
      assert.deepEqual([response.body.error.code, response.body.error.message], [code, message]);
      assert.equal((await api.request('GET', `/assemblies/${id}`)).status, 404);
    }
    assert.deepEqual(await ffmpegCalls(), []);
  });

  it('refuses at submit a narration longer than the video + 2 frames; pads a shorter one and trims ≤ 2 frames (M3)', async () => {
    const longer = await api.request('POST', '/assemblies', { body: assemblyBody('a-long', { narration: 'videos/v/narration-6.1s.wav' }) });
    assert.equal(longer.status, 422);
    assert.equal(longer.body.error.code, 'narration_longer_than_video');
    assert.equal(longer.body.error.message, 'narration is 6100 ms, the scenes are 6000 ms (at most 2 frames longer is allowed)');

    await api.request('POST', '/assemblies', { body: assemblyBody('a-short', { narration: 'videos/v/narration-5.5s.wav' }) });
    const shorter = await finished(api, 'a-short');
    assert.equal(shorter.status, 'done', JSON.stringify(shorter));
    assert.deepEqual([shorter.narration_ms, shorter.padded_ms, shorter.trimmed_ms, shorter.duration_ms], [5500, 500, 0, 6000]);

    await api.request('POST', '/assemblies', { body: assemblyBody('a-edge', { narration: 'videos/v/narration-6.06s.wav' }) });
    const edge = await finished(api, 'a-edge');
    assert.equal(edge.status, 'done', JSON.stringify(edge));
    assert.deepEqual([edge.narration_ms, edge.padded_ms, edge.trimmed_ms], [6060, 0, 60]);
  });

  it('checks the frame count of each scene against the request (H1): objects or scene_frames', async () => {
    const ok = await api.request('POST', '/assemblies', {
      body: assemblyBody('a-frames', { scenes: [{ path: 'renders/v/s001.mp4', frames: 60 }, 'renders/v/s002.mp4', { path: 'renders/v/s003.mp4', frames: 60 }] }),
    });
    assert.equal(ok.status, 202, JSON.stringify(ok.body));
    const done = await finished(api, 'a-frames');
    assert.equal(done.status, 'done');
    assert.equal(done.frames, 180);

    for (const [id, extra] of [
      ['a-frames-obj', { scenes: [{ path: 'renders/v/s001.mp4', frames: 61 }, 'renders/v/s002.mp4'] }],
      ['a-frames-list', { scenes: ['renders/v/s001.mp4', 'renders/v/s002.mp4'], scene_frames: [60, 59] }],
    ]) {
      const response = await api.request('POST', '/assemblies', { body: assemblyBody(id, extra) });
      assert.equal(response.status, 422, id);
      assert.equal(response.body.error.code, 'frame_mismatch');
      assert.match(response.body.error.message, /^scenes\[[01]\] has 60 frames; (61|59) expected$/);
    }
  });

  it('fails with frame_mismatch when the encoded video does not have the sum of the scene frames (H1)', async () => {
    process.env.FAKE_FF_FRAME_DELTA = '-1';
    await api.request('POST', '/assemblies', { body: assemblyBody('a-drop') });
    const failed = await finished(api, 'a-drop');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error_code, 'frame_mismatch');
    assert.equal(failed.error, 'frame_mismatch: the encoded video has 179 frames; the scenes have 180');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'a-drop', 'work')));
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'v', 'a-drop.mp4')));
  });

  it('fails with frame_mismatch at job start when a scene changed after submit', async () => {
    const scene = await put(media, 'renders/later/s001.mp4', 'duration=2');
    process.env.FAKE_HF_SLEEP_MS = '600';
    const pidFile = path.join(media.base, `pid-frames-${Date.now()}`);
    process.env.FAKE_PID_FILE = pidFile;
    await api.request('POST', '/assemblies', { body: assemblyBody('a-busy') });
    const queued = await api.request('POST', '/assemblies', {
      body: assemblyBody('a-changed', { scenes: [{ path: 'renders/later/s001.mp4', frames: 60 }, 'renders/v/s002.mp4', 'renders/v/s003.mp4'] }),
    });
    assert.equal(queued.body.status, 'queued');
    await waitFor(async () => readFile(pidFile, 'utf8').then(Boolean, () => false));
    await writeFile(scene, 'duration=2 frames=59');

    assert.equal((await finished(api, 'a-busy')).status, 'done');
    const changed = await finished(api, 'a-changed');
    assert.equal(changed.status, 'failed');
    assert.equal(changed.error_code, 'frame_mismatch');
    assert.equal(changed.error, 'scenes[0] has 59 frames; 60 expected');
  });

  it('refuses scenes that are not MP4 or whose frame rate is not the requested fps (M1, L4)', async () => {
    const notMp4 = await api.request('POST', '/assemblies', { body: assemblyBody('a-mkv', { scenes: ['renders/v/notmp4-s007.mp4'] }) });
    assert.equal(notMp4.status, 422);
    assert.equal(notMp4.body.error.code, 'invalid_media');
    assert.match(notMp4.body.error.message, /not an MP4 file \(ffprobe format matroska,webm\)/);

    const fps = await api.request('POST', '/assemblies', { body: assemblyBody('a-fps25', { scenes: ['renders/v/fps25-s005.mp4'] }) });
    assert.equal(fps.status, 422);
    assert.equal(fps.body.error.code, 'fps_mismatch');
    assert.equal(fps.body.error.message, 'scenes[0] is at 25/1 fps; the assembly is at 30 fps');

    const matching = await api.request('POST', '/assemblies', { body: assemblyBody('a-fps25-ok', { scenes: ['renders/v/fps25-6s.mp4'], fps: 25 }) });
    assert.equal(matching.status, 202, JSON.stringify(matching.body));
    const done = await finished(api, 'a-fps25-ok');
    assert.equal(done.status, 'done', JSON.stringify(done));
    assert.equal(done.frames, 150);
  });

  it('reports loudness warnings and the normalization type; the job is still done (M6)', async () => {
    process.env.FAKE_EBUR128_I = '-15.6';
    process.env.FAKE_EBUR128_PEAK = '-0.6';
    process.env.FAKE_LOUDNORM_TYPE = 'dynamic';
    await api.request('POST', '/assemblies', { body: assemblyBody('a-warn') });
    const done = await finished(api, 'a-warn');
    assert.equal(done.status, 'done');
    assert.equal(done.loudness.normalization_type, 'dynamic');
    assert.deepEqual(done.warnings.map((warning) => warning.code), ['loudness_off_target', 'true_peak_over']);
    assert.equal(done.music_gain_db, null);
  });

  it('fails the job when the delivered file cannot be probed (L7)', async () => {
    process.env.FAKE_FFPROBE_FAIL_ON = path.join('a-probe', 'work', 'output.mp4');
    await api.request('POST', '/assemblies', { body: assemblyBody('a-probe') });
    const failed = await finished(api, 'a-probe');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error, 'check: the delivered file could not be probed');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'v', 'a-probe.mp4')));
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'a-probe', 'work')));
  });

  it('fails a step that runs past RENDER_TIMEOUT_S and removes the work folder', async () => {
    await api.close();
    api = await startService(media, { renderTimeoutMs: 1500 });
    process.env.FAKE_HF_SLEEP_MS = '5000';
    await api.request('POST', '/assemblies', { body: assemblyBody('a-deadline') });
    const failed = await finished(api, 'a-deadline');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error, 'video: timed out');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'a-deadline', 'work')));
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'v', 'a-deadline.mp4')));
  });

  it('refuses symlinks: a target name with a newline, at output, into renders/.service (M1)', async () => {
    const dir = path.join(media.mediaRoot, 'renders', 'links');
    await mkdir(dir, { recursive: true });
    await writeFile(path.join(dir, "a\nfile '.mp4"), 'media');
    await symlink(path.join(dir, "a\nfile '.mp4"), path.join(dir, 'newline.mp4'));
    await mkdir(path.join(media.mediaRoot, 'renders', '.service', 'other', 'work'), { recursive: true });
    await writeFile(path.join(media.mediaRoot, 'renders', '.service', 'other', 'work', 'video.mp4'), 'media');
    await symlink(path.join(media.mediaRoot, 'renders', '.service', 'other', 'work', 'video.mp4'), path.join(dir, 'service.mp4'));
    await symlink(path.join(media.mediaRoot, 'renders', 'v', 's001.mp4'), path.join(dir, 'out.mp4'));

    for (const [id, extra, code] of [
      ['a-link-nl', { scenes: ['renders/links/newline.mp4'] }, 'invalid_path'],
      ['a-link-svc', { scenes: ['renders/links/service.mp4'] }, 'path_escape'],
      ['a-link-out', { output: 'renders/links/out.mp4' }, 'path_escape'],
    ]) {
      const response = await api.request('POST', '/assemblies', { body: assemblyBody(id, extra) });
      assert.equal(response.status, 422, `${id}: ${JSON.stringify(response.body)}`);
      assert.equal(response.body.error.code, code, JSON.stringify(response.body));
    }
    assert.equal(await readFile(path.join(media.mediaRoot, 'renders', 'v', 's001.mp4'), 'utf8'), 'media', 'the link target is untouched');
    await rm(path.join(media.mediaRoot, 'renders', '.service', 'other'), { recursive: true, force: true });
  });

  it('refuses an output outside renders/ (L11)', async () => {
    const response = await api.request('POST', '/assemblies', { body: assemblyBody('a-out', { output: 'videos/v/final.mp4' }) });
    assert.equal(response.status, 422);
    assert.equal(response.body.error.message, 'output must be below renders/');
  });

  it('fails when MEDIA_ROOT lacks free space', async () => {
    await api.close();
    api = await startService(media, { minFreeGb: 10 });
    api.service.hyperframes.measureFree = async () => 1024 ** 3;
    await api.request('POST', '/assemblies', { body: assemblyBody('a-disk') });
    const failed = await finished(api, 'a-disk');
    assert.match(failed.error, /^not enough free disk space on MEDIA_ROOT: 1\.0 GB free/);
    assert.deepEqual(await ffmpegCalls(), []);
  });

  it('kills the running step on shutdown and reports the job as interrompido after a restart', async () => {
    process.env.FAKE_HF_SLEEP_MS = '20000';
    await api.request('POST', '/assemblies', { body: assemblyBody('a-stop') });
    await waitFor(async () => (await api.request('GET', '/assemblies/a-stop')).body.status === 'running');
    await api.close();

    delete process.env.FAKE_HF_SLEEP_MS;
    api = await startService(media);
    const status = await api.request('GET', '/assemblies/a-stop');
    assert.equal(status.body.status, 'failed');
    assert.match(status.body.error, /^interrompido/);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.service', 'a-stop')), ['status.json']);
  });

  it('after a restart, an assembly persisted as running is failed (interrompido) and stays an assembly', async () => {
    await api.close();
    const dir = path.join(media.mediaRoot, 'renders', '.service', 'a-crashed');
    await mkdir(path.join(dir, 'work'), { recursive: true });
    await writeFile(path.join(dir, 'work', 'video.mp4'), 'partial');
    await writeFile(path.join(dir, 'status.json'), JSON.stringify({ id: 'a-crashed', kind: 'assembly', status: 'running', progress: 0.4, output: 'renders/v/a-crashed.mp4' }));

    api = await startService(media);
    const status = await api.request('GET', '/assemblies/a-crashed');
    assert.equal(status.body.status, 'failed');
    assert.equal(status.body.kind, 'assembly');
    assert.match(status.body.error, /^interrompido/);
    await assert.rejects(stat(path.join(dir, 'work')));
    assert.equal((await api.request('GET', '/renders/a-crashed')).status, 404);
  });
});
