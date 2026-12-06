import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { cp, mkdir, readdir, readFile, realpath, stat, symlink, writeFile } from 'node:fs/promises';
import { request as httpRequest } from 'node:http';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { DURATION_TOLERANCE_S, parseRemotionRequest, parseRenderRequest, remotionArgs, remotionCompositionId, remotionFfmpegArgs, remotionJob } from '../lib/args.mjs';
import { killJobProcesses, readCmdline } from '../lib/procfs.mjs';
import { RenderQueue } from '../lib/queue.mjs';
import { BROWSER_MARKER as LIB_BROWSER_MARKER, browserPidFromLine, outputProblem, parseOutputProbe, remotionProgressFromLine } from '../lib/remotion.mjs';
import { BROWSER_MARKER, mediaFolder, serveMedia } from '../bin/remotion-render.mjs';
import { bundleContentHash, sourceHash } from '../remotion/bundle-hash.mjs';
import { FAKE_BUNDLE_SHA, isAlive, makeMediaRoot, readCalls, startService, statusFile, testConfig, waitFor } from './support/helpers.mjs';

const base = { id: 'scene-1', engine: 'remotion', template: 'timeline', composition_dir: 'renders/v/scenes/s001/h/composition', output: 'renders/v/scenes/s001/h/scene.mp4', frames: 127 };

describe('remotion requests', () => {
  it('parses the T16a body with defaults (fps 30, bitrate 20M, variables {})', () => {
    assert.deepEqual(parseRenderRequest(base, { workers: 1 }), {
      id: 'scene-1',
      engine: 'remotion',
      template: 'timeline',
      compositionDir: 'renders/v/scenes/s001/h/composition',
      output: 'renders/v/scenes/s001/h/scene.mp4',
      fps: 30,
      frames: 127,
      quality: null,
      videoBitrate: '20M',
      variables: {},
    });
  });

  it('keeps HyperFrames bodies as they were (no engine, or engine hyperframes)', () => {
    const hyperframes = { id: 'v1', composition_dir: 'c', output: 'renders/v1.mp4' };
    const expected = parseRenderRequest(hyperframes, { workers: 1 });
    assert.equal(expected.engine, undefined);
    assert.deepEqual(parseRenderRequest({ ...hyperframes, engine: 'hyperframes' }, { workers: 1 }), expected);
    assert.deepEqual(parseRenderRequest({ ...hyperframes, engine: null }, { workers: 1 }), expected);
  });

  it('accepts duration_s equal to frames / fps within 1 µs (6 decimals as T14c writes them)', () => {
    for (const duration of [127 / 30, 4.233333, '4.233333', 4.233333 + 0.9e-6]) {
      assert.equal(parseRemotionRequest({ ...base, variables: { duration_s: duration } }).frames, 127, String(duration));
    }
    assert.equal(parseRemotionRequest({ ...base, fps: 25, frames: 100, variables: { duration_s: 4 } }).fps, 25);
    assert.ok(DURATION_TOLERANCE_S === 1e-6);
  });

  const refused = [
    [{ engine: 'blender' }, 'invalid_value'],
    [{ engine: 'REMOTION' }, 'invalid_value'],
    [{ template: 'thumbnail' }, 'unknown_template'],
    [{ template: 'image-motion' }, 'unknown_template'],
    [{ template: undefined }, 'unknown_template'],
    [{ frames: undefined }, 'invalid_value'],
    [{ frames: null }, 'invalid_value'],
    [{ frames: 0 }, 'invalid_value'],
    [{ frames: 12.5 }, 'invalid_value'],
    [{ frames: '127' }, 'invalid_value'],
    [{ frames: 86_400 * 30 + 1 }, 'invalid_value'],
    [{ fps: 0 }, 'invalid_value'],
    [{ variables: { duration_s: 4.2 } }, 'duration_mismatch'],
    [{ variables: { duration_s: 4.233333 + 1.5e-6 } }, 'duration_mismatch'],
    [{ variables: { duration_s: 'abc' } }, 'duration_mismatch'],
    [{ variables: { duration_s: 9 } }, 'duration_mismatch'],
    [{ variables: [] }, 'invalid_value'],
    [{ variables: { a: { constructor: 1 } } }, 'invalid_value'],
    [{ composition: 'index.html' }, 'unknown_field'],
    [{ workers: 1 }, 'unknown_field'],
    [{ composition_dir: '../outside' }, 'path_escape'],
    [{ composition_dir: '/abs' }, 'path_escape'],
    [{ composition_dir: 'renders/.service/x' }, 'path_escape'],
    [{ composition_dir: 'renders/-x' }, 'invalid_path'],
    [{ output: 'renders/x.mov' }, 'invalid_value'],
    [{ output: '../x.mp4' }, 'path_escape'],
    [{ quality: 'ultra' }, 'invalid_value'],
    [{ video_bitrate: '20M; ls' }, 'invalid_value'],
    [{ id: '../x' }, 'invalid_id'],
  ];
  for (const [change, code] of refused) {
    it(`refuses ${JSON.stringify(change)} with ${code}`, () => {
      assert.throws(() => parseRenderRequest({ ...base, ...change }, { workers: 1 }), (error) => error.status === 422 && error.code === code);
    });
  }

  it('maps template keys to Remotion composition ids', () => {
    assert.deepEqual(['image_motion', 'timeline', 'labeled_diagram', 'narrator_card', 'character_clip'].map(remotionCompositionId), ['image-motion', 'timeline', 'labeled-diagram', 'narrator-card', 'character-clip']);
  });

  it('builds the job file and an argument array without a shell; variables only in the file', () => {
    const request = parseRemotionRequest({ ...base, template: 'labeled_diagram', quality: 'draft', video_bitrate: '12M', variables: { title: '$(rm -rf /); `x`' } });
    const job = remotionJob(request, { bundleDir: '/opt/remotion-bundle', compositionDir: '/media/c', output: '/media/w/output.mp4', browserExecutable: '/opt/shell', concurrency: 1, timeoutMs: 1000 });
    assert.deepEqual(job, {
      serve_url: '/opt/remotion-bundle',
      composition: 'labeled-diagram',
      composition_dir: '/media/c',
      output: '/media/w/output.mp4',
      fps: 30,
      frames: 127,
      video_bitrate: '12M',
      x264_preset: 'veryfast',
      jpeg_quality: 80,
      concurrency: 1,
      browser_executable: '/opt/shell',
      timeout_ms: 1000,
      variables: { title: '$(rm -rf /); `x`' },
    });
    assert.equal(remotionJob(parseRemotionRequest(base), { bundleDir: 'b', compositionDir: 'c', output: 'o', browserExecutable: null, concurrency: 1, timeoutMs: 1 }).x264_preset, 'medium');
    assert.deepEqual(remotionArgs('/media/renders/.service/x/remotion-job.json'), ['render', '--job=/media/renders/.service/x/remotion-job.json']);
  });

  it('rewrites Remotion FFmpeg calls to the HyperFrames intermediate time base (no forced 90000 timescale)', () => {
    const encode = ['-r', '30', '-f', 'image2pipe', '-i', '-', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-preset', 'medium', '-video_track_timescale', '90000', '-b:v', '20M', '-y', '/w/out.mp4'];
    assert.deepEqual(remotionFfmpegArgs(encode), ['-r', '30', '-f', 'image2pipe', '-i', '-', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-preset', 'medium', '-b:v', '20M', '-y', '/w/out.mp4']);
    const copy = ['-i', '/w/pre.mp4', '-c:v', 'copy', '-an', '-y', '/w/out.mp4'];
    assert.deepEqual(remotionFfmpegArgs(copy), copy, 'other calls unchanged');
  });

  it('reads progress lines of the Remotion child', () => {
    assert.equal(remotionProgressFromLine('@remotion-progress {"progress":0.42}'), 0.42);
    assert.equal(remotionProgressFromLine('x @remotion-progress {"progress":1}'), 1);
    for (const line of ['@remotion-progress {"progress":1.5}', '@remotion-progress {bad', 'rendered 42%', '@hf-progress {"pct":50}']) {
      assert.equal(remotionProgressFromLine(line), null, line);
    }
  });

  it('reads the browser pid line of the child (same marker on both sides), nothing else', () => {
    assert.equal(LIB_BROWSER_MARKER, BROWSER_MARKER);
    assert.equal(browserPidFromLine('@remotion-browser {"pid":4242}'), 4242);
    for (const line of ['@remotion-browser {"pid":1}', '@remotion-browser {"pid":-5}', '@remotion-browser {"pid":"12"}', '@remotion-browser {bad', 'x @remotion-browser {"pid":4242}', '']) {
      assert.equal(browserPidFromLine(line), null, line);
    }
  });

  it('checks the output: H.264, 1920x1080, the request fps, yuv420p, no audio, exact frames (L1)', () => {
    const answer = (video = {}, audio = false) => JSON.stringify({
      streams: [{ codec_type: 'video', codec_name: 'h264', width: 1920, height: 1080, r_frame_rate: '30/1', pix_fmt: 'yuv420p', nb_frames: '127', ...video }, ...(audio ? [{ codec_type: 'audio' }] : [])],
      format: { format_name: 'mov,mp4,m4a,3gp,3g2,mj2', duration: '4.233333' },
    });
    const request = { fps: 30, frames: 127 };
    assert.equal(outputProblem(parseOutputProbe(answer()), request), null);
    assert.equal(parseOutputProbe(answer()).durationS, 4.233333);
    const cases = [
      [answer({ codec_name: 'vp9' }), 'invalid_output', /not an H\.264 video \(vp9\)/],
      [answer({ width: 1080, height: 1920 }), 'invalid_output', /1080x1920; 1920x1080 expected/],
      [answer({ r_frame_rate: '30000/1001' }), 'invalid_output', /30000\/1001 fps; 30 expected/],
      [answer({ pix_fmt: 'yuvj420p' }), 'invalid_output', /yuvj420p; yuv420p expected/],
      [answer({}, true), 'invalid_output', /1 audio stream/],
      [answer({ nb_frames: '126' }), 'frame_mismatch', /126 frames written; 127 requested/],
      ['{"streams":[{"codec_type":"audio"}]}', 'invalid_output', /no readable video stream/],
      ['not json', 'invalid_output', /no readable video stream/],
    ];
    for (const [stdout, code, message] of cases) {
      const problem = outputProblem(parseOutputProbe(stdout), request);
      assert.equal(problem?.code, code, stdout);
      assert.match(problem.message, message);
    }
    assert.equal(outputProblem(parseOutputProbe(answer({ r_frame_rate: '25/1', nb_frames: '100' })), { fps: 25, frames: 100 }), null);
  });
});

describe('remotion renders over HTTP', () => {
  let media;
  let api;
  let callsFile;

  const body = (id, extra = {}) => ({ ...base, id, composition_dir: 'rscenes/s1', output: `renders/${id}/scene.mp4`, frames: 120, ...extra });

  async function finished(id) {
    return waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
    });
  }

  before(async () => {
    media = await makeMediaRoot();
    await mkdir(path.join(media.mediaRoot, 'rscenes', 's1', 'media'), { recursive: true });
    await writeFile(path.join(media.mediaRoot, 'rscenes', 's1', 'media', 'image.jpg'), 'jpeg');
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
    for (const name of ['FAKE_CALLS_FILE', 'FAKE_HF_MODE', 'FAKE_HF_SLEEP_MS', 'FAKE_REMOTION_FRAME_DELTA', 'FAKE_REMOTION_BROWSER', 'FAKE_BROWSER_PID_FILE', 'FAKE_REMOTION_PROBE']) {
      delete process.env[name];
    }
  });

  it('renders: 202 with engine remotion, then done with output, duration, progress and the job sent to the child', async () => {
    const submitted = await api.request('POST', '/renders', { body: body('rm-ok', { variables: { year: '1854', duration_s: 4 } }) });
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    assert.equal(submitted.body.engine, 'remotion');
    assert.equal(submitted.body.kind, 'render');

    const done = await finished('rm-ok');
    assert.equal(done.status, 'done', JSON.stringify(done));
    assert.equal(done.engine, 'remotion');
    assert.equal(done.output, 'renders/rm-ok/scene.mp4');
    assert.equal(done.duration_ms, 4000);
    assert.equal(done.progress, 1);
    assert.ok(done.started_at);
    assert.ok(!done.log_tail.some((line) => line.includes('@remotion-progress')), 'progress lines are not log lines');
    assert.equal(await readFile(path.join(media.mediaRoot, 'renders', 'rm-ok', 'scene.mp4'), 'utf8'), 'fake mp4 duration=4 frames=120 remotion {"year":"1854","duration_s":4}');

    const calls = await readCalls(callsFile);
    const child = calls.find((call) => call.tool === 'remotion' && call.args[0] === 'render');
    const workDir = path.join(media.mediaRoot, 'renders', '.service', 'rm-ok', 'work');
    const jobFile = path.join(workDir, 'remotion-job.json');
    assert.deepEqual(child.args, ['render', `--job=${jobFile}`]);
    assert.ok(!child.args.join(' ').includes('1854'), 'variables never go on the command line');
    const { job, tmpdir } = calls.find((call) => call.tool === 'remotion-job');
    assert.equal(tmpdir, workDir, 'the child runs with TMPDIR = the job work folder');
    assert.equal(job.serve_url, media.remotionBundleDir);
    assert.equal(job.composition, 'timeline');
    assert.equal(job.composition_dir, path.join(media.mediaRoot, 'rscenes', 's1'));
    assert.equal(job.output, path.join(workDir, 'output.mp4'));
    assert.deepEqual([job.fps, job.frames, job.video_bitrate, job.concurrency], [30, 120, '20M', 1]);
    assert.equal(job.browser_executable, process.execPath, 'the image headless shell (PRODUCER_HEADLESS_SHELL_PATH; the fake chromium here)');
    assert.equal(calls.some((call) => call.tool === 'hyperframes' && call.args[0] === 'render'), false, 'HyperFrames is not used');
    await assert.rejects(stat(workDir), 'the work folder (job file and the temporary files) is removed');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'rm-ok', 'remotion-job.json')));
    assert.equal(JSON.parse(await readFile(statusFile(media, 'rm-ok'), 'utf8')).engine, 'remotion');
  });

  it('is idempotent by id; the same id with the other engine is 409, both ways', async () => {
    assert.equal((await api.request('POST', '/renders', { body: body('rm-same') })).status, 202);
    await finished('rm-same');
    const again = await api.request('POST', '/renders', { body: body('rm-same', { frames: 60 }) });
    assert.equal(again.status, 200);
    assert.equal(again.body.status, 'done');
    const hyperframes = await api.request('POST', '/renders', { body: { id: 'rm-same', composition_dir: 'compositions/smoke', output: 'renders/x/v.mp4' } });
    assert.equal(hyperframes.status, 409);
    assert.equal(hyperframes.body.error.code, 'id_conflict');

    assert.equal((await api.request('POST', '/renders', { body: { id: 'hf-first', composition_dir: 'compositions/smoke', output: 'renders/hf-first/v.mp4' } })).status, 202);
    const remotion = await api.request('POST', '/renders', { body: body('hf-first') });
    assert.equal(remotion.status, 409);
    assert.match(remotion.body.error.message, /hyperframes render/);
    const assembly = await api.request('POST', '/assemblies', { body: { id: 'rm-same', scenes: ['renders/rm-same/scene.mp4'], narration: 'n.wav', output: 'renders/a/final.mp4' } });
    assert.equal(assembly.status, 409);
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'remotion' && call.args[0] === 'render').length, 1);
  });

  it('a status persisted without engine (before decision 102) is a HyperFrames render', async () => {
    await mkdir(path.dirname(statusFile(media, 'old-job')), { recursive: true });
    await writeFile(statusFile(media, 'old-job'), JSON.stringify({ id: 'old-job', status: 'done', output: 'renders/old.mp4' }));
    assert.equal((await api.request('GET', '/renders/old-job')).body.engine, 'hyperframes');
    assert.equal((await api.request('POST', '/renders', { body: body('old-job') })).status, 409);
  });

  it('refuses at submit a missing or symlinked composition folder and queues nothing', async () => {
    const missing = await api.request('POST', '/renders', { body: body('rm-missing', { composition_dir: 'rscenes/nope' }) });
    assert.equal(missing.status, 422);
    assert.equal(missing.body.error.code, 'not_found');
    await mkdir(path.join(media.mediaRoot, 'rscenes', 'linked', 'media'), { recursive: true });
    await symlink('/etc/passwd', path.join(media.mediaRoot, 'rscenes', 'linked', 'media', 'image.jpg'));
    const linked = await api.request('POST', '/renders', { body: body('rm-linked', { composition_dir: 'rscenes/linked' }) });
    assert.equal(linked.status, 422);
    assert.equal(linked.body.error.code, 'path_escape');
    for (const id of ['rm-missing', 'rm-linked']) {
      assert.equal((await api.request('GET', `/renders/${id}`)).status, 404);
    }
    assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'remotion' && call.args[0] === 'render').length, 0);
  });

  it('refuses a template, frames or duration that do not fit (422, nothing queued)', async () => {
    for (const [change, code] of [[{ template: 'thumbnail' }, 'unknown_template'], [{ frames: undefined }, 'invalid_value'], [{ variables: { duration_s: 5 } }, 'duration_mismatch']]) {
      const response = await api.request('POST', '/renders', { body: body('rm-bad', change) });
      assert.equal(response.status, 422, JSON.stringify(change));
      assert.equal(response.body.error.code, code);
    }
    assert.equal((await api.request('GET', '/renders/rm-bad')).status, 404);
  });

  it('fails a render whose child fails, with the error and its tail, and leaves no output', async () => {
    process.env.FAKE_HF_MODE = 'fail';
    await api.request('POST', '/renders', { body: body('rm-fail') });
    const failed = await finished('rm-fail');
    assert.equal(failed.status, 'failed');
    assert.match(failed.error, /^remotion render: exit 1 — remotion render: Error: composition crashed/);
    assert.equal(failed.log_tail.at(-1), 'remotion render: Error: composition crashed');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'rm-fail', 'scene.mp4')));
  });

  it('fails a render that writes no file', async () => {
    process.env.FAKE_HF_MODE = 'empty';
    await api.request('POST', '/renders', { body: body('rm-empty') });
    assert.equal((await finished('rm-empty')).error, 'remotion render: no output written');
  });

  it('fails with frame_mismatch when the MP4 does not have exactly the requested frames', async () => {
    process.env.FAKE_REMOTION_FRAME_DELTA = '-1';
    await api.request('POST', '/renders', { body: body('rm-frames') });
    const failed = await finished('rm-frames');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error_code, 'frame_mismatch');
    assert.match(failed.error, /119 frames written; 120 requested/);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'rm-frames', 'scene.mp4')));
  });

  it('fails at job start when the folder changed after submit (symlink added)', async () => {
    process.env.FAKE_HF_SLEEP_MS = '600';
    await mkdir(path.join(media.mediaRoot, 'rscenes', 'later', 'media'), { recursive: true });
    // A slow HyperFrames job first holds the only slot, so the Remotion job starts after the change below.
    await api.request('POST', '/renders', { body: { id: 'hf-slow', composition_dir: 'compositions/smoke', output: 'renders/hf-slow/v.mp4' } });
    assert.equal((await api.request('POST', '/renders', { body: body('rm-later', { composition_dir: 'rscenes/later' }) })).status, 202);
    await symlink('/etc/hostname', path.join(media.mediaRoot, 'rscenes', 'later', 'media', 'x.jpg'));
    const failed = await finished('rm-later');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error_code, 'path_escape');
  });

  it('without a bundle: /health stays 200 ok (HyperFrames healthy), remotion_ok false with the reason; submit 503 engine_unavailable', async () => {
    await api.close();
    api = await startService(media, { remotionBundleDir: path.join(media.base, 'no-bundle') });
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.status, 200);
    assert.equal(health.body.ok, true);
    assert.equal(health.body.remotion_ok, false);
    assert.match(health.body.remotion_problem, /no Remotion bundle \(index\.html\) in .*no-bundle/);
    assert.equal(health.body.remotion_bundle, null);
    assert.equal(health.body.remotion, '4.0.548');
    const response = await api.request('POST', '/renders', { body: body('rm-nobundle') });
    assert.equal(response.status, 503);
    assert.equal(response.body.error.code, 'engine_unavailable');
    assert.match(response.body.error.message, /no Remotion bundle/);
    const hyperframes = await api.request('POST', '/renders', { body: { id: 'hf-nobundle', composition_dir: 'compositions/smoke', output: 'renders/hf-nobundle/v.mp4' } });
    assert.equal(hyperframes.status, 202, 'HyperFrames renders still run');
  });

  it('with a Remotion child that cannot even report its version: /health 200 ok, remotion null, remotion_ok false', async () => {
    await api.close();
    api = await startService(media, { commands: { ...testConfig(media).commands, remotion: ['/nonexistent/remotion-render'] } });
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.status, 200);
    assert.deepEqual(
      [health.body.ok, health.body.hyperframes, health.body.remotion, health.body.remotion_bundle, health.body.remotion_ok],
      [true, '0.10.15', null, FAKE_BUNDLE_SHA, false],
    );
    assert.match(health.body.remotion_problem, /did not report a version/);
    assert.equal((await api.request('POST', '/renders', { body: body('rm-noversion') })).status, 503);
  });

  it('remotion_bundle_stale: false when bundle.json source_sha256 = the mounted sources, true otherwise (logged), null without it', async () => {
    const copy = path.join(media.base, `bundle-stale-${Date.now()}`);
    await cp(media.remotionBundleDir, copy, { recursive: true });
    const warnings = [];
    const staleOf = async (manifest) => {
      await writeFile(path.join(copy, 'bundle.json'), JSON.stringify(manifest));
      await api.close();
      api = await startService(media, { remotionBundleDir: copy });
      api.service.remotion.logger = { warn: (message) => warnings.push(message) };
      return (await api.request('GET', '/health', { token: null })).body;
    };
    const fresh = await staleOf({ remotion: '4.0.548', source_sha256: await sourceHash() });
    assert.deepEqual([fresh.remotion_bundle_stale, fresh.remotion_ok, fresh.ok], [false, true, true]);
    const stale = await staleOf({ remotion: '4.0.548', source_sha256: '0'.repeat(64) });
    assert.deepEqual([stale.remotion_bundle_stale, stale.remotion_ok, stale.ok], [true, true, true], 'stale is a warning, not an outage');
    assert.equal(warnings.length, 1);
    assert.match(warnings[0], /rebuild the image/);
    assert.equal((await staleOf({ remotion: '4.0.548' })).remotion_bundle_stale, null);
  });

  for (const [mode, label] of [['report', 'reported by the child'], ['silent', 'found by its command line']]) {
    for (const outcome of ['ok', 'fail']) {
      it(`kills the detached browser (${label}) after a render that ends ${outcome}; no work folder left`, async () => {
        const pidFile = path.join(media.base, `browser-${mode}-${outcome}.pid`);
        process.env.FAKE_REMOTION_BROWSER = mode;
        process.env.FAKE_BROWSER_PID_FILE = pidFile;
        process.env.FAKE_HF_MODE = outcome;
        const id = `rm-browser-${mode}-${outcome}`;
        await api.request('POST', '/renders', { body: body(id) });
        const status = await finished(id);
        assert.equal(status.status, outcome === 'ok' ? 'done' : 'failed', JSON.stringify(status));
        assert.ok(!status.log_tail.some((line) => line.includes('@remotion-browser')), 'the pid line is not a log line');
        const pid = Number(await readFile(pidFile, 'utf8'));
        await waitFor(async () => !(await isAlive(pid)), 3000);
        await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', id, 'work')));
      });
    }
  }

  it('a timed-out render: the child group and the detached browser are killed, status failed, no work folder', async () => {
    await api.close();
    api = await startService(media, { renderTimeoutMs: 1500 });
    const pidFile = path.join(media.base, 'browser-timeout.pid');
    Object.assign(process.env, { FAKE_REMOTION_BROWSER: 'report', FAKE_BROWSER_PID_FILE: pidFile, FAKE_HF_MODE: 'slow' });
    await api.request('POST', '/renders', { body: body('rm-timeout') });
    const failed = await finished('rm-timeout');
    assert.equal(failed.status, 'failed');
    assert.match(failed.error, /timed out/);
    const pid = Number(await readFile(pidFile, 'utf8'));
    await waitFor(async () => !(await isAlive(pid)), 3000);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'rm-timeout', 'work')));
  });

  it('a shutdown during a render: interrupted, the detached browser killed, no work folder', async () => {
    const pidFile = path.join(media.base, 'browser-shutdown.pid');
    Object.assign(process.env, { FAKE_REMOTION_BROWSER: 'silent', FAKE_BROWSER_PID_FILE: pidFile, FAKE_HF_MODE: 'slow' });
    await api.request('POST', '/renders', { body: body('rm-shutdown') });
    await waitFor(async () => (await api.request('GET', '/renders/rm-shutdown')).body.status === 'running');
    await waitFor(async () => (await readFile(pidFile, 'utf8').catch(() => '')) !== '');
    await api.close();
    const stopped = JSON.parse(await readFile(statusFile(media, 'rm-shutdown'), 'utf8'));
    assert.deepEqual([stopped.status, stopped.error_code], ['failed', 'interrupted']);
    const pid = Number(await readFile(pidFile, 'utf8'));
    await waitFor(async () => !(await isAlive(pid)), 3000);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'rm-shutdown', 'work')));
    process.env.FAKE_HF_MODE = 'ok';
    api = await startService(media);
  });

  const badOutputs = [
    [{ r_frame_rate: '25/1' }, /runs at 25\/1 fps; 30 expected/],
    [{ width: 1280, height: 720 }, /1280x720; 1920x1080 expected/],
    [{ pix_fmt: 'yuv444p' }, /pixel format is yuv444p; yuv420p expected/],
    [{ audio: true }, /1 audio stream\(s\); none expected/],
    [{ codec_name: 'hevc' }, /not an H\.264 video \(hevc\)/],
  ];
  for (const [probe, message] of badOutputs) {
    it(`fails with invalid_output when ffprobe says ${JSON.stringify(probe)}, and leaves no output`, async () => {
      process.env.FAKE_REMOTION_PROBE = JSON.stringify(probe);
      const id = `rm-probe-${Object.keys(probe).join('-').replace(/_/g, '-')}`;
      await api.request('POST', '/renders', { body: body(id) });
      const failed = await finished(id);
      assert.equal(failed.status, 'failed');
      assert.equal(failed.error_code, 'invalid_output');
      assert.match(failed.error, message);
      await assert.rejects(stat(path.join(media.mediaRoot, 'renders', id, 'scene.mp4')));
    });
  }

  it('reports the bundle hash in /health', async () => {
    const health = await api.request('GET', '/health', { token: null });
    assert.equal(health.body.remotion_bundle, FAKE_BUNDLE_SHA);
  });

  it('remotion_bundle is the sha256 of the bundle content: a changed or added file changes it, bundle.json does not', async () => {
    const copy = path.join(media.base, `bundle-copy-${Date.now()}`);
    await cp(media.remotionBundleDir, copy, { recursive: true });
    const healthOf = async () => {
      await api.close();
      api = await startService(media, { remotionBundleDir: copy });
      return (await api.request('GET', '/health', { token: null })).body.remotion_bundle;
    };
    assert.equal(await healthOf(), FAKE_BUNDLE_SHA);
    await writeFile(path.join(copy, 'bundle.json'), JSON.stringify({ remotion: 'other', bundle_sha256: 'f'.repeat(64) }));
    assert.equal(await healthOf(), FAKE_BUNDLE_SHA, 'the manifest is not part of the content');
    assert.equal(await bundleContentHash(copy), FAKE_BUNDLE_SHA);

    await writeFile(path.join(copy, 'bundle.js'), 'console.log(2)');
    const changed = await healthOf();
    assert.match(changed, /^[0-9a-f]{64}$/);
    assert.notEqual(changed, FAKE_BUNDLE_SHA);
    await mkdir(path.join(copy, 'static'), { recursive: true });
    await writeFile(path.join(copy, 'static', 'font.woff2'), 'x');
    const added = await healthOf();
    assert.notEqual(added, changed);
    await symlink('/etc/hostname', path.join(copy, 'link.txt'));
    assert.equal(await healthOf(), added, 'symlinks are not content');
  });

  it('a Remotion job running when the service stops is failed (interrompido) after the restart, without leftovers', async () => {
    process.env.FAKE_HF_MODE = 'slow';
    await api.request('POST', '/renders', { body: body('rm-restart') });
    await waitFor(async () => (await api.request('GET', '/renders/rm-restart')).body.status === 'running');
    await api.close();
    const stopped = JSON.parse(await readFile(statusFile(media, 'rm-restart'), 'utf8'));
    assert.equal(stopped.status, 'failed');
    assert.equal(stopped.error_code, 'interrupted');

    process.env.FAKE_HF_MODE = 'ok';
    api = await startService(media);
    const status = await api.request('GET', '/renders/rm-restart');
    assert.equal(status.body.status, 'failed');
    assert.equal(status.body.engine, 'remotion');
    assert.match(status.body.error, /^interrompido/);
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'rm-restart', 'work')));
  });
});

describe('RenderQueue engines', () => {
  it('recovers a running Remotion job as interrupted and keeps its engine', async () => {
    const media = await makeMediaRoot();
    try {
      const serviceDir = path.join(media.mediaRoot, 'renders', '.service');
      await mkdir(path.join(serviceDir, 'rm-1', 'work'), { recursive: true });
      await writeFile(path.join(serviceDir, 'rm-1', 'status.json'), JSON.stringify({ id: 'rm-1', kind: 'render', engine: 'remotion', status: 'running' }));
      const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async () => ({}) });
      assert.equal(await queue.recover(), 1);
      const status = await queue.get('rm-1', 'render');
      assert.deepEqual([status.status, status.error_code, status.engine], ['failed', 'interrupted', 'remotion']);
      await assert.rejects(stat(path.join(serviceDir, 'rm-1', 'work')));
    } finally {
      await media.cleanup();
    }
  });

  it('recover() removes the job file, Chrome profile and temporary files of an interrupted Remotion job (and an old-style job file)', async () => {
    const media = await makeMediaRoot();
    try {
      const serviceDir = path.join(media.mediaRoot, 'renders', '.service');
      const work = path.join(serviceDir, 'rm-2', 'work');
      await mkdir(path.join(work, 'puppeteer_dev_chrome_profile-abc', 'Default'), { recursive: true });
      await mkdir(path.join(work, 'remotion-v4-0-548-assets-xyz'), { recursive: true });
      await writeFile(path.join(work, 'remotion-job.json'), '{}');
      await writeFile(path.join(work, 'output.mp4'), 'partial');
      await writeFile(path.join(serviceDir, 'rm-2', 'remotion-job.json'), '{}');
      await writeFile(path.join(serviceDir, 'rm-2', 'status.json'), JSON.stringify({ id: 'rm-2', kind: 'render', engine: 'remotion', status: 'running' }));
      const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async () => ({}) });
      assert.equal(await queue.recover(), 1);
      assert.deepEqual(await readdir(path.join(serviceDir, 'rm-2')), ['status.json']);
    } finally {
      await media.cleanup();
    }
  });
});

describe('killJobProcesses', () => {
  it('never kills a process whose command line does not name the work folder, even when its pid is reported', async () => {
    const media = await makeMediaRoot();
    const other = spawn(process.execPath, ['-e', 'setInterval(() => {}, 1000)', '--', path.join(media.base, 'other', 'work-x')], { detached: true, stdio: 'ignore' });
    try {
      const marker = path.join(media.base, 'job', 'work');
      const sibling = spawn(process.execPath, ['-e', 'setInterval(() => {}, 1000)', '--', `${marker}2/x`], { detached: true, stdio: 'ignore' });
      const target = spawn(process.execPath, ['-e', "process.on('SIGTERM', () => {}); setInterval(() => {}, 1000)", '--', `--user-data-dir=${marker}/profile`], { detached: true, stdio: 'ignore' });
      await waitFor(async () => (await readCmdline(target.pid))?.includes(marker) === true, 3000);
      const killed = await killJobProcesses(marker, { reportedPids: [other.pid, sibling.pid, process.pid] });
      assert.deepEqual(killed, [target.pid]);
      assert.equal(await isAlive(target.pid), false);
      assert.equal(await isAlive(other.pid), true, 'a reported pid that does not name the folder is left alone');
      assert.equal(await isAlive(sibling.pid), true, '`<work>2/…` is another folder');
      sibling.kill('SIGKILL');
    } finally {
      other.kill('SIGKILL');
      await media.cleanup();
    }
  });
});

/** Raw GET (fetch would normalise `..` before sending it). */
function rawGet(port, pathname, method = 'GET') {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path: pathname, method }, (res) => {
      const chunks = [];
      res.on('data', (chunk) => chunks.push(chunk));
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks) }));
    });
    req.on('error', reject);
    req.end();
  });
}

describe('Remotion child media server', () => {
  it('serves only files of the scene media/ folder, on 127.0.0.1, below a random prefix', async () => {
    const media = await makeMediaRoot();
    const dir = path.join(media.mediaRoot, 'rscenes', 'serve');
    await mkdir(path.join(dir, 'media', 'sub'), { recursive: true });
    await writeFile(path.join(dir, 'media', 'image.jpg'), 'jpeg bytes');
    await writeFile(path.join(dir, 'media', 'sub', 'logo.png'), 'png bytes');
    await writeFile(path.join(dir, 'media', '.hidden'), 'secret');
    await writeFile(path.join(dir, 'index.html'), 'not media');
    await writeFile(path.join(media.mediaRoot, 'outside.txt'), 'outside');
    const server = await serveMedia(dir);
    try {
      const url = new URL(server.base);
      assert.equal(url.hostname, '127.0.0.1');
      assert.match(url.pathname, /^\/[0-9a-f-]{36}$/);
      const prefix = url.pathname;
      const image = await rawGet(url.port, `${prefix}/media/image.jpg`);
      assert.equal(image.status, 200);
      assert.equal(image.headers['content-type'], 'image/jpeg');
      assert.equal(image.body.toString(), 'jpeg bytes');
      assert.equal((await rawGet(url.port, `${prefix}/media/sub/logo.png`)).headers['content-type'], 'image/png');
      assert.equal((await rawGet(url.port, `${prefix}/media/image.jpg`, 'HEAD')).status, 200);
      for (const bad of [
        `${prefix}/media/../index.html`,
        `${prefix}/media/%2e%2e/index.html`,
        `${prefix}/media/..%2f..%2f..%2foutside.txt`,
        `${prefix}/media/.hidden`,
        `${prefix}/media/`,
        `${prefix}/media/sub`,
        `${prefix}/index.html`,
        `${prefix}/media/%zz`,
        '/media/image.jpg',
        `/other/media/image.jpg`,
      ]) {
        assert.equal((await rawGet(url.port, bad)).status, 404, bad);
      }
      assert.equal((await rawGet(url.port, `${prefix}/media/image.jpg`, 'POST')).status, 404);
    } finally {
      await server.close();
      await media.cleanup();
    }
  });

  it('answers 404 for everything when the folder has no media/', async () => {
    const media = await makeMediaRoot();
    await mkdir(path.join(media.mediaRoot, 'rscenes', 'empty'), { recursive: true });
    const server = await serveMedia(path.join(media.mediaRoot, 'rscenes', 'empty'));
    try {
      const url = new URL(server.base);
      assert.equal((await rawGet(url.port, `${url.pathname}/media/index.html`)).status, 404);
    } finally {
      await server.close();
      await media.cleanup();
    }
  });

  it('refuses media/ as a symlink (inside or outside the folder) or as a file, before serving anything (L2)', async () => {
    const media = await makeMediaRoot();
    try {
      const scenes = path.join(media.mediaRoot, 'rscenes');
      await mkdir(path.join(scenes, 'inside', 'real'), { recursive: true });
      await symlink('real', path.join(scenes, 'inside', 'media'));
      await mkdir(path.join(scenes, 'outside'), { recursive: true });
      await symlink(media.base, path.join(scenes, 'outside', 'media'));
      await mkdir(path.join(scenes, 'dangling'), { recursive: true });
      await symlink('/nonexistent', path.join(scenes, 'dangling', 'media'));
      await mkdir(path.join(scenes, 'file'), { recursive: true });
      await writeFile(path.join(scenes, 'file', 'media'), 'not a folder');
      for (const name of ['inside', 'outside', 'dangling']) {
        await assert.rejects(serveMedia(path.join(scenes, name)), /media must not be a symlink/, name);
      }
      await assert.rejects(mediaFolder(path.join(scenes, 'file')), /media must be a folder/);
      await mkdir(path.join(scenes, 'ok', 'media'), { recursive: true });
      assert.equal(await mediaFolder(path.join(scenes, 'ok')), path.join(await realpath(scenes), 'ok', 'media'));
      // The scene folder itself reached through a symlink: media resolves inside its real path, which is fine.
      await symlink(path.join(scenes, 'ok'), path.join(scenes, 'ok-link'));
      assert.equal(await mediaFolder(path.join(scenes, 'ok-link')), path.join(await realpath(scenes), 'ok', 'media'));
    } finally {
      await media.cleanup();
    }
  });
});
