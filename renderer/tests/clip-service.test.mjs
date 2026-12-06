import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdir, readdir, readFile, rm, stat, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { CLIP_PLACEHOLDER, ClipFitter, estimateClipWorkBytes } from '../lib/clip.mjs';
import { MediaProber } from '../lib/probe.mjs';
import { stageTemplate } from '../lib/templates.mjs';
import { RENDERER_ROOT, argValue, fakeCommand, isAlive, makeMediaRoot, readCalls, startService, statusFile, waitFor } from './support/helpers.mjs';

/**
 * `POST /probe` and the character_clip scenes through the HTTP API, with the fake tools (tests/support/fake-tools.mjs):
 * the fake ffprobe answers what a file's text says (`frames=100 fps=25 …`), the fake ffmpeg writes a fitted clip
 * with the frames it was asked for, the fake engines write into their output what the folder they rendered held.
 */

const ENV = ['FAKE_CALLS_FILE', 'FAKE_HF_MODE', 'FAKE_HF_SLEEP_MS', 'FAKE_PROBE_SLEEP_MS', 'FAKE_COUNT_SLEEP_MS', 'FAKE_NO_PACKET_COUNT', 'FAKE_FIT_FRAME_DELTA', 'FAKE_FIT_SIZE', 'FAKE_FF_FAIL_ON', 'FAKE_PID_FILE'];
/** The clip the tests use: 4 s at 25 fps, 1280×720, with sound (like a Flow clip). */
const CLIP = 'fake clip frames=100 fps=25 width=1280 height=720 audio';
const CLIP_VARS = { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 };

async function put(media, relative, content) {
  const file = path.join(media.mediaRoot, relative);
  await mkdir(path.dirname(file), { recursive: true });
  await writeFile(file, content);

  return file;
}

describe('POST /probe', () => {
  let media;
  let api;
  let callsFile;

  before(async () => {
    media = await makeMediaRoot();
    await put(media, 'characters/c1/clips/c03.mp4', CLIP);
    await put(media, 'characters/c1/clips/flow.webm', 'fake clip frames=101 fps=25 width=1920 height=1080 nonb');
    await put(media, 'characters/c1/clips/voice.m4a', 'novideo audio');
    await mkdir(path.join(media.mediaRoot, 'characters', 'c1', 'folder.mp4'), { recursive: true });
    await symlink(path.join(media.mediaRoot, 'characters', 'c1', 'clips', 'c03.mp4'), path.join(media.mediaRoot, 'characters', 'c1', 'link.mp4'));
    await symlink(path.join(media.mediaRoot, 'characters', 'c1', 'clips'), path.join(media.mediaRoot, 'characters', 'linked-dir'));
  });

  after(() => media.cleanup());

  beforeEach(async () => {
    callsFile = path.join(media.base, `calls-${Date.now()}-${Math.random()}.jsonl`);
    process.env.FAKE_CALLS_FILE = callsFile;
    api = await startService(media);
  });

  afterEach(async () => {
    await api.close();
    for (const name of ENV) {
      delete process.env[name];
    }
  });

  const probe = (body, options = {}) => api.request('POST', '/probe', { body, ...options });

  it('answers duration, frames, fps, size, codec, pixel format and audio of a clip (one ffprobe, argument array)', async () => {
    const response = await probe({ path: 'characters/c1/clips/c03.mp4' });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.deepEqual(response.body, { duration_ms: 4000, frames: 100, fps: 25, width: 1280, height: 720, codec: 'h264', pix_fmt: 'yuv420p', has_audio: true });
    const calls = (await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe');
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0].args.slice(0, 2), ['-protocol_whitelist', 'file']);
    assert.equal(calls[0].args.at(-1), path.join(await realRoot(media), 'characters', 'c1', 'clips', 'c03.mp4'));
  });

  it('counts the frames when the container has no frame count (WebM): packets first, no decoding', async () => {
    const response = await probe({ path: 'characters/c1/clips/flow.webm' });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.equal(response.body.frames, 101);
    assert.equal(response.body.has_audio, false);
    const calls = (await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe');
    assert.equal(calls.length, 2);
    assert.ok(calls[1].args.includes('-count_packets') && !calls[1].args.includes('-count_frames'));
    assert.equal(calls[1].args[calls[1].args.indexOf('-select_streams') + 1], '0');
  });

  it('decodes and counts the frames only when the packet count is missing (T18g L2)', async () => {
    process.env.FAKE_NO_PACKET_COUNT = '1';
    const response = await probe({ path: 'characters/c1/clips/flow.webm' });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.equal(response.body.frames, 101);
    const calls = (await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe');
    assert.deepEqual(calls.slice(1).map((call) => (call.args.includes('-count_packets') ? 'packets' : 'frames')), ['packets', 'frames']);
  });

  it('maps and counts the video stream the probe found, not "the first video" (an attached picture comes first) (T18g L1)', async () => {
    await put(media, 'characters/c1/clips/cover.mp4', 'fake clip frames=100 fps=25 cover audio nonb');
    const response = await probe({ path: 'characters/c1/clips/cover.mp4' });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.deepEqual([response.body.width, response.body.height, response.body.frames], [1920, 1080, 100]);
    const calls = (await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe');
    assert.equal(calls[1].args[calls[1].args.indexOf('-select_streams') + 1], '1', 'stream 1, behind the picture');
  });

  it('refuses a playlist named .mp4: the demuxer is not in the whitelist (T18g M1)', async () => {
    await put(media, 'characters/c1/clips/playlist.mp4', '#EXTM3U\n#EXTINF:4,\n/etc/passwd\n#EXT-X-ENDLIST\n');
    const response = await probe({ path: 'characters/c1/clips/playlist.mp4' });
    assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_media']);
    const calls = (await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe');
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0].args.slice(0, 4), ['-protocol_whitelist', 'file', '-format_whitelist', 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm']);
  });

  it('refuses a file without a video stream (422 invalid_media)', async () => {
    const response = await probe({ path: 'characters/c1/clips/voice.m4a' });
    assert.equal(response.status, 422);
    assert.equal(response.body.error.code, 'invalid_media');
  });

  it('404 not_found for a missing file; 422 for a folder, a symlink, a path through a symlink, an escape or a reserved path', async () => {
    const cases = [
      [{ path: 'characters/c1/clips/nope.mp4' }, 404, 'not_found'],
      [{ path: 'characters/nope/clips/c03.mp4' }, 404, 'not_found'],
      [{ path: 'characters/c1/clips/c03.mp4/x' }, 404, 'not_found'],
      [{ path: 'characters/c1/folder.mp4' }, 422, 'invalid_path'],
      [{ path: 'characters/c1/link.mp4' }, 422, 'path_escape'],
      [{ path: 'characters/linked-dir/c03.mp4' }, 422, 'path_escape'],
      [{ path: '../etc/passwd' }, 422, 'path_escape'],
      [{ path: '/etc/passwd' }, 422, 'path_escape'],
      [{ path: 'renders/.service/x/status.json' }, 422, 'path_escape'],
      [{ path: 'characters/c1/clips/c03.mp4', extra: true }, 422, 'unknown_field'],
      [{}, 422, 'invalid_path'],
    ];
    for (const [body, status, code] of cases) {
      const response = await probe(body);
      assert.deepEqual([response.status, response.body?.error?.code], [status, code], JSON.stringify(body));
    }
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'ffprobe').length, 0, 'nothing probed');
  });

  it('needs the token', async () => {
    for (const token of [null, 'wrong-token']) {
      assert.equal((await probe({ path: 'characters/c1/clips/c03.mp4' }, { token })).status, 401);
    }
  });

  it('runs at most PROBE_CONCURRENCY probes at once: the next one gets 503 with Retry-After', async () => {
    process.env.FAKE_PROBE_SLEEP_MS = '800';
    const responses = await Promise.all([0, 1, 2].map((index) => new Promise((resolve) => {
      setTimeout(() => resolve(probe({ path: 'characters/c1/clips/c03.mp4' })), index * 100);
    })));
    assert.deepEqual(responses.map((response) => response.status).sort(), [200, 200, 503]);
    const busy = responses.find((response) => response.status === 503);
    assert.equal(busy.body.error.code, 'busy');
    assert.equal(busy.headers.get('retry-after'), '1');
  });

  it('answers 504 probe_timeout when ffprobe takes longer than the limit (frames counted within the same limit)', async () => {
    await api.close();
    api = await startService(media, { probeTimeoutMs: 300 });
    process.env.FAKE_PROBE_SLEEP_MS = '2000';
    const slow = await probe({ path: 'characters/c1/clips/c03.mp4' });
    assert.deepEqual([slow.status, slow.body.error.code], [504, 'probe_timeout']);
    delete process.env.FAKE_PROBE_SLEEP_MS;
    process.env.FAKE_COUNT_SLEEP_MS = '2000';
    const counting = await probe({ path: 'characters/c1/clips/flow.webm' });
    assert.deepEqual([counting.status, counting.body.error.code], [504, 'probe_timeout']);
    assert.match(counting.body.error.message, /counting frames/);
  });

  it('a client that goes away frees its slot (its ffprobe is killed)', async () => {
    process.env.FAKE_PROBE_SLEEP_MS = '5000';
    const controller = new AbortController();
    const gone = probe({ path: 'characters/c1/clips/c03.mp4' }, { signal: controller.signal }).catch((error) => error);
    await new Promise((resolve) => setTimeout(resolve, 300));
    controller.abort();
    await gone;
    delete process.env.FAKE_PROBE_SLEEP_MS;
    const started = Date.now();
    await waitFor(async () => {
      const both = await Promise.all([probe({ path: 'characters/c1/clips/c03.mp4' }), probe({ path: 'characters/c1/clips/c03.mp4' })]);
      return both.every((response) => response.status === 200);
    }, 3000);
    assert.ok(Date.now() - started < 3000, 'both slots free well before the 5 s probe would have ended');
  });
});

async function realRoot(media) {
  const { realpath } = await import('node:fs/promises');

  return realpath(media.mediaRoot);
}

describe('character_clip scenes (fitted clip, both engines)', () => {
  let media;
  let api;
  let callsFile;
  let root;

  async function finished(id) {
    return waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
    });
  }

  /** HyperFrames scene folder of a character_clip scene, as T18a's writer makes it (template + _shared + media). */
  async function hyperframesScene(name, durationS, clip = CLIP) {
    const source = await put(media, `sources/${name}.mp4`, clip);
    await stageTemplate({ key: 'character_clip', targetDir: path.join(media.mediaRoot, 'scenes', name), durationS, media: { 'clip.mp4': source } });

    return `scenes/${name}`;
  }

  const hfBody = (id, dir, variables = {}) => ({ id, composition_dir: dir, output: `renders/${id}/scene.mp4`, variables: { ...CLIP_VARS, ...variables } });

  before(async () => {
    media = await makeMediaRoot();
    root = await realRoot(media);
    await put(media, 'rscenes/cc/media/clip.mp4', CLIP);
  });

  after(() => media.cleanup());

  beforeEach(async () => {
    callsFile = path.join(media.base, `calls-${Date.now()}-${Math.random()}.jsonl`);
    process.env.FAKE_CALLS_FILE = callsFile;
    process.env.FAKE_HF_MODE = 'ok';
    api = await startService(media);
  });

  afterEach(async () => {
    await api.close();
    for (const name of ENV) {
      delete process.env[name];
    }
  });

  it('HyperFrames: fits the clip into a copy of the folder and renders the copy; the original folder is untouched', async () => {
    const dir = await hyperframesScene('hold', 6);
    const before = await readdir(path.join(media.mediaRoot, dir), { recursive: true });
    const submitted = await api.request('POST', '/renders', { body: hfBody('cc-hold', dir) });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished('cc-hold');
    assert.equal(done.status, 'done', JSON.stringify(done));

    const output = await readFile(path.join(media.mediaRoot, done.output), 'utf8');
    assert.match(output, /\[page src fitted; clip fake mp4 duration=6 frames=180 width=1920 height=1080 fitted setpts=\(PTS-STARTPTS\)\/0\.8 source=clip\.mp4\]$/);

    const calls = await readCalls(callsFile);
    const fit = calls.find((call) => call.tool === 'ffmpeg' && call.args.includes('-frames:v'));
    assert.equal(fit.args[fit.args.indexOf('-frames:v') + 1], '180', '6 s at 30 fps');
    assert.equal(fit.args[fit.args.indexOf('-i') + 1], path.join(root, dir, 'media', 'clip.mp4'), 'the original clip is the input');
    const render = calls.find((call) => call.tool === 'hyperframes' && call.args[0] === 'render');
    assert.equal(render.args[1], path.join(root, 'renders', '.service', 'cc-hold', 'work', 'composition'));
    assert.equal(argValue(render.args, '--composition'), 'index.html');

    assert.deepEqual(await readdir(path.join(media.mediaRoot, dir), { recursive: true }), before, 'nothing added to the scene folder (no _vendor, no fitted clip)');
    assert.equal((await stat(path.join(media.mediaRoot, dir, 'media', 'clip.mp4'))).nlink, 1, 'the hard links of the work copy went with it');
    assert.ok((await readFile(path.join(media.mediaRoot, dir, 'index.html'), 'utf8')).includes(`src="${CLIP_PLACEHOLDER}"`), 'the original page keeps its placeholder');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'cc-hold', 'work')), 'work folder removed');
  });

  it('HyperFrames: a slowed clip (4 s into 4.5 s) and a trimmed one (4 s into 3 s)', async () => {
    for (const [name, seconds, frames, setpts] of [['slow', 4.5, 135, 'setpts=(PTS-STARTPTS)/0.888889'], ['trim', 3, 90, 'setpts=PTS-STARTPTS']]) {
      const dir = await hyperframesScene(name, seconds);
      await api.request('POST', '/renders', { body: hfBody(`cc-${name}`, dir) });
      const done = await finished(`cc-${name}`);
      assert.equal(done.status, 'done', JSON.stringify(done));
      const output = await readFile(path.join(media.mediaRoot, done.output), 'utf8');
      assert.ok(output.includes(`frames=${frames} width=1920 height=1080 fitted ${setpts} `), output);
    }
  });

  it('refuses at submit a clip that is missing, unreadable, without video, or not what clip_frames/clip_fps say (422, nothing queued)', async () => {
    const dir = await hyperframesScene('refuse', 6);
    await put(media, `${dir}/media/voice.mp4`, 'novideo audio');
    const cases = [
      [{ clip: undefined }, 'invalid_value'],
      [{ clip_frames: undefined }, 'invalid_value'],
      [{ clip: 'media/nope.mp4' }, 'not_found'],
      [{ clip: 'media/voice.mp4' }, 'invalid_media'],
      [{ clip_frames: 99 }, 'clip_mismatch'],
      [{ clip_fps: 24 }, 'clip_mismatch'],
    ];
    for (const [index, [change, code]] of cases.entries()) {
      const response = await api.request('POST', '/renders', { body: hfBody(`cc-refuse-${index}`, dir, change) });
      assert.deepEqual([response.status, response.body.error?.code], [422, code], `${JSON.stringify(change)}: ${JSON.stringify(response.body)}`);
      assert.equal((await api.request('GET', `/renders/cc-refuse-${index}`)).status, 404);
    }
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'ffmpeg' || call.tool === 'hyperframes').length, 0);
  });

  it('fails the job when the fitted clip does not have the scene frames or size, or FFmpeg fails; no output', async () => {
    const dir = await hyperframesScene('broken', 6);
    for (const [id, env, code, message] of [
      ['cc-frames', { FAKE_FIT_FRAME_DELTA: '-1' }, 'frame_mismatch', /fitted clip has 179 frames at 1920x1080; 180 frames/],
      ['cc-size', { FAKE_FIT_SIZE: '1280x720' }, 'frame_mismatch', /180 frames at 1280x720/],
      ['cc-ffmpeg', { FAKE_FF_FAIL_ON: 'setpts' }, null, /^fit clip: exit 1/],
    ]) {
      Object.assign(process.env, env);
      await api.request('POST', '/renders', { body: hfBody(id, dir) });
      const failed = await finished(id);
      for (const name of Object.keys(env)) {
        delete process.env[name];
      }
      assert.equal(failed.status, 'failed', id);
      assert.equal(failed.error_code, code, id);
      assert.match(failed.error, message);
      await assert.rejects(stat(path.join(media.mediaRoot, 'renders', id, 'scene.mp4')));
      await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', id, 'work')));
    }
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render').length, 0, 'never rendered');
  });

  it('fails at job start when the clip changed after submit (checked again)', async () => {
    const dir = await hyperframesScene('later', 6);
    process.env.FAKE_HF_SLEEP_MS = '600';
    await api.request('POST', '/renders', { body: { id: 'cc-slow', composition_dir: 'compositions/smoke', output: 'renders/cc-slow/v.mp4' } });
    assert.equal((await api.request('POST', '/renders', { body: hfBody('cc-later', dir) })).status, 202);
    await writeFile(path.join(media.mediaRoot, dir, 'media', 'clip.mp4'), 'fake clip frames=90 fps=25');
    const failed = await finished('cc-later');
    assert.deepEqual([failed.status, failed.error_code], ['failed', 'clip_mismatch']);
  });

  it('Remotion: the child renders the fitted copy of the media folder (exactly the scene frames)', async () => {
    const body = {
      id: 'rm-cc', engine: 'remotion', template: 'character_clip', composition_dir: 'rscenes/cc', output: 'renders/rm-cc/scene.mp4',
      fps: 30, frames: 135, variables: { ...CLIP_VARS, duration_s: 4.5 },
    };
    const submitted = await api.request('POST', '/renders', { body });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const done = await finished('rm-cc');
    assert.equal(done.status, 'done', JSON.stringify(done));
    const output = await readFile(path.join(media.mediaRoot, done.output), 'utf8');
    assert.match(output, /\[clip fake mp4 duration=4\.5 clip_frames=135 width=1920 height=1080 fitted setpts=\(PTS-STARTPTS\)\/0\.888889 source=clip\.mp4\]$/);
    const job = (await readCalls(callsFile)).find((call) => call.tool === 'remotion-job').job;
    assert.equal(job.composition_dir, path.join(root, 'renders', '.service', 'rm-cc', 'work', 'composition'));
    assert.equal(job.composition, 'character-clip');
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'rscenes', 'cc', 'media')), ['clip.mp4'], 'original media folder untouched');
    assert.equal((await stat(path.join(media.mediaRoot, 'rscenes', 'cc', 'media', 'clip.mp4'))).nlink, 1, 'link count back to 1 once the work folder is gone');

    const mismatch = await api.request('POST', '/renders', { body: { ...body, id: 'rm-cc-bad', variables: { ...body.variables, clip_frames: 120 } } });
    assert.deepEqual([mismatch.status, mismatch.body.error.code], [422, 'clip_mismatch']);
  });

  it('snapshots fit the clip too, in renders/.staging (removed afterwards), with the variables injected', async () => {
    const dir = await hyperframesScene('still', 6);
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [5.5], output_dir: 'stills/cc', variables: { ...CLIP_VARS, on_screen_text: 'Cogwick points' } } });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    const seen = await readFile(path.join(media.mediaRoot, 'stills', 'cc', 'seen-index.html'), 'utf8');
    assert.ok(seen.includes('src="media/_fitted_clip.mp4"'));
    assert.ok(seen.includes('window.__hfVariables') && seen.includes('Cogwick points'));
    assert.match(await readFile(path.join(media.mediaRoot, 'stills', 'cc', 'seen-dir.txt'), 'utf8'), /renders\/\.staging\/[0-9a-f-]{36}$/);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), [], 'staging and its frame cache removed');

    const bad = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/cc2', variables: { ...CLIP_VARS, clip_frames: 7 } } });
    assert.deepEqual([bad.status, bad.body.error.code], [422, 'clip_mismatch']);
    process.env.FAKE_FIT_FRAME_DELTA = '2';
    const failed = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/cc3', variables: CLIP_VARS } });
    assert.deepEqual([failed.status, failed.body.error.code], [500, 'snapshot_failed']);
    assert.match(failed.body.error.message, /182 frames/);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
    await rm(path.join(media.mediaRoot, 'stills'), { recursive: true, force: true });
  });

  it('a snapshot whose FFmpeg fit fails answers 500 snapshot_failed with the tail and leaves no staging (T18g)', async () => {
    const dir = await hyperframesScene('still-fail', 6);
    process.env.FAKE_FF_FAIL_ON = 'setpts';
    const failed = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/cc4', variables: CLIP_VARS } });
    assert.deepEqual([failed.status, failed.body.error.code], [500, 'snapshot_failed']);
    assert.match(failed.body.error.message, /^fit clip: exit 1/);
    assert.ok(failed.body.error.log_tail.some((line) => line.startsWith('[fit] ')));
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes').length, 0);
  });

  it('refuses a playlist named .mp4 at submit (the whitelist leaves no demuxer for it), for both engines (T18g M1)', async () => {
    const dir = await hyperframesScene('playlist', 6, '#EXTM3U\n#EXTINF:4,\n/etc/passwd\n#EXT-X-ENDLIST\n');
    const hf = await api.request('POST', '/renders', { body: hfBody('cc-playlist', dir) });
    assert.deepEqual([hf.status, hf.body.error.code], [422, 'invalid_media']);
    await put(media, 'rscenes/playlist/media/clip.mp4', '#EXTM3U\n#EXTINF:4,\n/etc/passwd\n#EXT-X-ENDLIST\n');
    const rm = await api.request('POST', '/renders', {
      body: { id: 'rm-playlist', engine: 'remotion', template: 'character_clip', composition_dir: 'rscenes/playlist', output: 'renders/rm-playlist/scene.mp4', fps: 30, frames: 180, variables: { ...CLIP_VARS, duration_s: 6 } },
    });
    assert.deepEqual([rm.status, rm.body.error.code], [422, 'invalid_media']);
    const calls = await readCalls(callsFile);
    assert.equal(calls.filter((call) => call.tool === 'ffmpeg' || call.tool === 'hyperframes' || call.tool === 'remotion-job').length, 0);
    assert.ok(calls.filter((call) => call.tool === 'ffprobe').every((call) => call.args.includes('-format_whitelist')));
  });

  it('fits the video stream the probe found when an attached picture comes first (-map 0:1) (T18g L1)', async () => {
    const dir = await hyperframesScene('covered', 6, `${CLIP} cover`);
    await api.request('POST', '/renders', { body: hfBody('cc-cover', dir) });
    const done = await finished('cc-cover');
    assert.equal(done.status, 'done', JSON.stringify(done));
    const fit = (await readCalls(callsFile)).find((call) => call.tool === 'ffmpeg' && call.args.includes('-frames:v'));
    assert.deepEqual(fit.args.slice(fit.args.indexOf('-map'), fit.args.indexOf('-map') + 2), ['-map', '0:1']);
    assert.deepEqual(fit.args.slice(fit.args.indexOf('-format_whitelist'), fit.args.indexOf('-i') + 1), ['-format_whitelist', 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm', '-i']);
  });

  it('refuses a clip_fps sent as text at submit, for both engines (T18g)', async () => {
    const dir = await hyperframesScene('textfps', 6);
    const hf = await api.request('POST', '/renders', { body: hfBody('cc-textfps', dir, { clip_fps: '25' }) });
    assert.deepEqual([hf.status, hf.body.error.code], [422, 'invalid_value']);
    const rm = await api.request('POST', '/renders', {
      body: { id: 'rm-textfps', engine: 'remotion', template: 'character_clip', composition_dir: 'rscenes/cc', output: 'renders/rm-textfps/scene.mp4', fps: 30, frames: 180, variables: { ...CLIP_VARS, clip_fps: '25', duration_s: 6 } },
    });
    assert.deepEqual([rm.status, rm.body.error.code], [422, 'invalid_value']);
  });

  it('a shutdown while FFmpeg fits the clip: interrupted, FFmpeg killed, no work folder (T18g)', async () => {
    const dir = await hyperframesScene('stop-fit', 6);
    const pidFile = path.join(media.base, 'fit-shutdown.pid');
    Object.assign(process.env, { FAKE_HF_SLEEP_MS: '30000', FAKE_PID_FILE: pidFile });
    assert.equal((await api.request('POST', '/renders', { body: hfBody('cc-stop-fit', dir) })).status, 202);
    await waitFor(async () => (await readFile(pidFile, 'utf8').catch(() => '')) !== '');
    await api.close();
    const stopped = JSON.parse(await readFile(statusFile(media, 'cc-stop-fit'), 'utf8'));
    assert.deepEqual([stopped.status, stopped.error_code], ['failed', 'interrupted']);
    const pid = Number(await readFile(pidFile, 'utf8'));
    await waitFor(async () => !(await isAlive(pid)), 3000);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'cc-stop-fit', 'work')));
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render').length, 0, 'never rendered');
    api = await startService(media);
  });

  it('a fit that eats the render timeout fails the job as a timeout, FFmpeg killed (T18g)', async () => {
    await api.close();
    api = await startService(media, { renderTimeoutMs: 1500 });
    const dir = await hyperframesScene('slow-fit', 6);
    const pidFile = path.join(media.base, 'fit-timeout.pid');
    Object.assign(process.env, { FAKE_HF_SLEEP_MS: '20000', FAKE_PID_FILE: pidFile });
    assert.equal((await api.request('POST', '/renders', { body: hfBody('cc-slow-fit', dir) })).status, 202);
    const failed = await finished('cc-slow-fit');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error, 'fit clip: timed out');
    await waitFor(async () => !(await isAlive(Number(await readFile(pidFile, 'utf8')))), 3000);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'cc-slow-fit', 'work')));
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render').length, 0, 'never rendered');
  });

  it('checks the free space again after the fit, with the clip frames added (507 for the job and the snapshot) (T18g M2)', async () => {
    await api.close();
    api = await startService(media, { minFreeGb: 10 });
    const GB = 1024 ** 3;
    const extra = estimateClipWorkBytes(180);
    // Plenty before the fit; right after it only the plain 10 GB, which leaves nothing for the frames.
    api.service.hyperframes.measureFree = async () => ((await readCalls(callsFile)).some((call) => call.tool === 'ffmpeg') ? 10 * GB + extra - 1 : 50 * GB);
    const dir = await hyperframesScene('space', 6);

    await api.request('POST', '/renders', { body: hfBody('cc-space', dir) });
    const failed = await finished('cc-space');
    assert.equal(failed.status, 'failed');
    assert.match(failed.error, /^not enough free disk space on MEDIA_ROOT: .* at least 10 GB required \(RENDER_MIN_FREE_GB\) plus ~[\d.]+ GB for the frames of the character clip$/);
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render').length, 0, 'not rendered');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'cc-space', 'work')));

    const snapshot = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/space', variables: CLIP_VARS } });
    assert.deepEqual([snapshot.status, snapshot.body.error.code], [507, 'insufficient_storage']);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);

    const remotionBody = { id: 'rm-space', engine: 'remotion', template: 'character_clip', composition_dir: 'rscenes/cc', output: 'renders/rm-space/scene.mp4', fps: 30, frames: 180, variables: { ...CLIP_VARS, duration_s: 6 } };
    await api.request('POST', '/renders', { body: remotionBody });
    const remotionFailed = await finished('rm-space');
    assert.equal(remotionFailed.status, 'failed');
    assert.match(remotionFailed.error, /plus ~[\d.]+ GB for the frames of the character clip$/);

    // With the room, the same scene renders.
    api.service.hyperframes.measureFree = async () => 50 * GB;
    await api.request('POST', '/renders', { body: hfBody('cc-space-ok', dir) });
    assert.equal((await finished('cc-space-ok')).status, 'done');
  });

  it('submit-time checks of a clip take a PROBE_CONCURRENCY slot: 503 busy + Retry-After while it is taken (T18g L5)', async () => {
    await api.close();
    api = await startService(media, { probeConcurrency: 1 });
    await put(media, 'characters/c1/clips/c03.mp4', CLIP);
    const dir = await hyperframesScene('slot', 6);
    process.env.FAKE_PROBE_SLEEP_MS = '1500';
    const holding = api.request('POST', '/probe', { body: { path: 'characters/c1/clips/c03.mp4' } });
    await new Promise((resolve) => setTimeout(resolve, 300));

    const refused = await api.request('POST', '/renders', { body: hfBody('cc-slot', dir) });
    assert.deepEqual([refused.status, refused.body.error.code, refused.headers.get('retry-after')], [503, 'busy', '1']);
    assert.equal((await api.request('GET', '/renders/cc-slot')).status, 404, 'nothing queued');
    const remotion = await api.request('POST', '/renders', {
      body: { id: 'rm-slot', engine: 'remotion', template: 'character_clip', composition_dir: 'rscenes/cc', output: 'renders/rm-slot/scene.mp4', fps: 30, frames: 180, variables: { ...CLIP_VARS, duration_s: 6 } },
    });
    assert.deepEqual([remotion.status, remotion.body.error.code], [503, 'busy']);

    assert.equal((await holding).status, 200);
    delete process.env.FAKE_PROBE_SLEEP_MS;
    assert.equal((await api.request('POST', '/renders', { body: hfBody('cc-slot', dir) })).status, 202, 'free again');
    assert.equal((await finished('cc-slot')).status, 'done', 'the job itself never waits for a slot');
  });

  it('reports clip_fit on /health: sha256 of lib/clip.mjs and remotion/src/clip-fit.js (T18g)', async () => {
    const hash = createHash('sha256');
    for (const [name, file] of [['clip.mjs', 'lib/clip.mjs'], ['clip-fit.js', 'remotion/src/clip-fit.js']]) {
      hash.update(name).update('\0').update(await readFile(path.join(RENDERER_ROOT, file))).update('\0');
    }
    const health = await api.request('GET', '/health', { token: null });
    assert.match(health.body.clip_fit, /^[0-9a-f]{64}$/);
    assert.equal(health.body.clip_fit, hash.digest('hex'));
  });
});

describe('the fit is planned from the request numbers (T18g L4)', () => {
  let media;
  let fitter;

  before(async () => {
    media = await makeMediaRoot();
    fitter = new ClipFitter({ ffmpeg: fakeCommand('ffmpeg'), prober: new MediaProber({ ffprobe: fakeCommand('ffprobe') }) });
  });

  after(() => media.cleanup());

  /** [label, clip text, clip_frames, clip_fps, scene frames at 30 fps, mode, speed] — the rate sits on, or just beside, a boundary. */
  const cases = [
    ['29.97 fps, rate 1.0 (999 frames into 1000 scene frames) → trim', 'frames=999 fps=29.97', 999, 29.97, 1000, 'trim', 1],
    ['29.97 fps, just under 1.0 (998 into 1000) → slow', 'frames=998 fps=29.97', 998, 29.97, 1000, 'slow', 998 / 29.97 / (1000 / 30)],
    ['23.976 fps, rate 1.0 (4995 into 6250) → trim', 'frames=4995 fps=23.976', 4995, 23.976, 6250, 'trim', 1],
    ['23.976 fps, rate 0.8 (1998 into 3125) → slow at 0.8, no hold', 'frames=1998 fps=23.976', 1998, 23.976, 3125, 'slow', 0.8],
    ['23.976 fps, just under 0.8 (1997 into 3125) → hold', 'frames=1997 fps=23.976', 1997, 23.976, 3125, 'hold', 0.8],
  ];
  for (const [label, text, clipFrames, clipFps, sceneFrames, mode, speed] of cases) {
    it(label, async () => {
      const compositionDir = path.join(media.mediaRoot, 'plan', label.replace(/\W+/g, '-'), 'scene');
      await mkdir(path.join(compositionDir, 'media'), { recursive: true });
      await writeFile(path.join(compositionDir, 'media', 'clip.mp4'), `fake clip ${text}`);
      const { plan } = await fitter.stage({
        compositionDir, targetDir: `${compositionDir}-work`, variables: { clip: 'media/clip.mp4', clip_frames: clipFrames, clip_fps: clipFps }, sceneFrames, fps: 30, timeoutMs: 20_000,
      });
      assert.equal(plan.mode, mode);
      assert.ok(Math.abs(plan.speed - speed) < 1e-9, `speed ${plan.speed} vs ${speed}`);
    });
  }
});
