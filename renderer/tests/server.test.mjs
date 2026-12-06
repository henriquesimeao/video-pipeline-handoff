import assert from 'node:assert/strict';
import { cp, mkdir, readdir, readFile, stat, symlink, writeFile } from 'node:fs/promises';
import { request as httpRequest } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { clipFitHash } from '../lib/clip.mjs';
import { FAKE_BUNDLE_SHA, FAKE_DOTLOTTIE_VERSION, FAKE_THREE_VERSION, argValue, isAlive, makeMediaRoot, readCalls, startService, statusFile, testConfig, waitFor } from './support/helpers.mjs';

const renderBody = (id, extra = {}) => ({
  id,
  composition_dir: 'compositions/smoke',
  output: `renders/${id}/video.mp4`,
  ...extra,
});

async function finished(api, id) {
  return waitFor(async () => {
    const response = await api.request('GET', `/renders/${id}`);
    return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
  });
}

/**
 * Copy of the smoke fixture at `compositions/<name>` with its root `data-duration="3"` replaced.
 */
async function compositionWithDuration(media, name, durationAttribute) {
  const dir = path.join(media.mediaRoot, 'compositions', name);
  await cp(path.join(media.mediaRoot, 'compositions', 'smoke'), dir, { recursive: true });
  const index = path.join(dir, 'index.html');
  const html = await readFile(index, 'utf8');
  await writeFile(index, html.replace('data-height="1080" data-duration="3"', `data-height="1080"${durationAttribute}`));

  return `compositions/${name}`;
}

describe('HTTP API', () => {
  let media;
  let api;
  let callsFile;

  before(async () => {
    media = await makeMediaRoot();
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
    for (const name of ['FAKE_CALLS_FILE', 'FAKE_HF_MODE', 'FAKE_HF_SLEEP_MS', 'FAKE_PID_FILE']) {
      delete process.env[name];
    }
  });

  it('GET /health needs no token and reports the versions', async () => {
    const response = await api.request('GET', '/health', { token: null });
    assert.equal(response.status, 200);
    assert.deepEqual(response.body, {
      ok: true,
      hyperframes: '0.10.15',
      ffmpeg: 'n8.0.1-fake',
      chromium: 'Chromium 149.0.7827.0',
      remotion: '4.0.548',
      remotion_bundle: FAKE_BUNDLE_SHA,
      remotion_bundle_stale: null,
      remotion_ok: true,
      remotion_problem: null,
      clip_fit: await clipFitHash(),
      dotlottie: FAKE_DOTLOTTIE_VERSION,
      three: FAKE_THREE_VERSION,
    });
    assert.match(response.body.clip_fit, /^[0-9a-f]{64}$/);
  });

  it('refuses requests without the right token', async () => {
    for (const token of [null, '', 'wrong-token']) {
      const response = await api.request('POST', '/renders', { token, body: renderBody('r-token') });
      assert.equal(response.status, 401);
      assert.equal(response.body.error.code, 'unauthorized');
      assert.ok(!JSON.stringify(response.body).includes('test-token'));
    }
    assert.equal((await api.request('GET', '/renders/r-token', { token: 'wrong' })).status, 401);
    assert.equal((await api.request('POST', '/snapshots', { token: null, body: {} })).status, 401);
    assert.deepEqual(await readCalls(callsFile), []);
  });

  it('renders a job: 202, then done with output, duration and log tail', async () => {
    const submitted = await api.request('POST', '/renders', { body: renderBody('r-ok', { variables: { title: 'Olá' }, quality: 'delivery', video_bitrate: '8M' }) });
    assert.equal(submitted.status, 202);
    assert.ok(['queued', 'running'].includes(submitted.body.status));
    assert.equal(submitted.body.id, 'r-ok');

    const done = await finished(api, 'r-ok');
    assert.equal(done.status, 'done', JSON.stringify(done));
    assert.equal(done.output, 'renders/r-ok/video.mp4');
    assert.equal(done.duration_ms, 3000);
    assert.equal(done.progress, 1);
    assert.ok(done.size_bytes > 0);
    assert.equal(done.log_tail.length, 50);
    assert.equal(done.log_tail.at(-1), '@hf-progress {"code":"assemble","pct":100}');

    const video = await readFile(path.join(media.mediaRoot, 'renders', 'r-ok', 'video.mp4'), 'utf8');
    assert.equal(video, 'fake mp4 {"title":"Olá"}');
    assert.equal(await readFile(path.join(media.mediaRoot, 'compositions', 'smoke', '_vendor', 'gsap.min.js'), 'utf8'), '/* fake gsap */');

    const render = (await readCalls(callsFile)).find((call) => call.args[0] === 'render');
    assert.equal(render.args[1], path.join(media.mediaRoot, 'compositions', 'smoke'));
    assert.equal(argValue(render.args, '--composition'), 'index.html');
    assert.equal(argValue(render.args, '--workers'), '1');
    assert.equal(argValue(render.args, '--variables-file'), path.join(media.mediaRoot, 'renders', '.service', 'r-ok', 'variables.json'));
    assert.ok(!render.args.join(' ').includes('Olá'), 'variables never go on the command line');
    assert.equal(argValue(render.args, '--output'), path.join(media.mediaRoot, 'renders', '.service', 'r-ok', 'work', 'output.mp4'));
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', '.service', 'r-ok', 'work')), 'the work folder is removed');

    // Final states are written to disk before memory changes: once GET says done, status.json says so too.
    const persisted = JSON.parse(await readFile(statusFile(media, 'r-ok'), 'utf8'));
    assert.equal(persisted.status, 'done');
    assert.equal(persisted.progress, 1);
    assert.equal(api.service.queue.jobs.has('r-ok'), false, 'finished jobs are served from status.json');
  });

  it('is idempotent: the same id returns the current status (200) and renders once', async () => {
    assert.equal((await api.request('POST', '/renders', { body: renderBody('r-same') })).status, 202);
    await finished(api, 'r-same');
    const again = await api.request('POST', '/renders', { body: renderBody('r-same', { fps: 60 }) });
    assert.equal(again.status, 200);
    assert.equal(again.body.status, 'done');
    assert.equal((await readCalls(callsFile)).filter((call) => call.args[0] === 'render').length, 1);
  });

  it('marks a failed render with the error and leaves no output', async () => {
    process.env.FAKE_HF_MODE = 'fail';
    await api.request('POST', '/renders', { body: renderBody('r-fail') });
    const failed = await finished(api, 'r-fail');
    assert.match(failed.error, /hyperframes render: exit 3 — Error: composition failed to load/);
    assert.equal(failed.log_tail.at(-1), 'Error: composition failed to load');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'r-fail', 'video.mp4')));
  });

  it('fails a render that writes no file', async () => {
    process.env.FAKE_HF_MODE = 'empty';
    await api.request('POST', '/renders', { body: renderBody('r-empty') });
    const failed = await finished(api, 'r-empty');
    assert.equal(failed.error, 'hyperframes render: no output written');
  });

  it('refuses paths that escape MEDIA_ROOT', async () => {
    for (const body of [
      renderBody('r-esc1', { composition_dir: '../outside' }),
      renderBody('r-esc2', { composition_dir: '/etc' }),
      renderBody('r-esc3', { output: '../../video.mp4' }),
      renderBody('r-esc4', { composition: '../../../etc/passwd.html' }),
    ]) {
      const response = await api.request('POST', '/renders', { body });
      assert.equal(response.status, 422, JSON.stringify(body));
      assert.equal(response.body.error.code, 'path_escape');
    }
  });

  it('refuses paths in the folders reserved for the service, also through a symlink', async () => {
    await symlink(path.join(media.mediaRoot, 'renders', '.service'), path.join(media.mediaRoot, 'service-link'));
    for (const body of [
      renderBody('r-res1', { output: 'renders/.service/r-res1/status.mp4' }),
      renderBody('r-res2', { output: 'renders/.staging/x.mp4' }),
      renderBody('r-res3', { composition_dir: 'renders/.staging' }),
      renderBody('r-res4', { output: 'service-link/r-res4/video.mp4' }),
    ]) {
      const response = await api.request('POST', '/renders', { body });
      assert.equal(response.status, 422, JSON.stringify(body));
      assert.equal(response.body.error.code, 'path_escape', JSON.stringify(response.body));
    }
    const snapshot = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'renders/.service/x' } });
    assert.equal(snapshot.status, 422);
  });

  it('refuses a composition or folder whose name starts with -', async () => {
    const composition = await api.request('POST', '/renders', { body: renderBody('r-dash1', { composition: '-x.html' }) });
    assert.equal(composition.status, 422);
    assert.equal(composition.body.error.code, 'invalid_path');
    const dir = await api.request('POST', '/renders', { body: renderBody('r-dash2', { composition_dir: 'compositions/--evil' }) });
    assert.equal(dir.status, 422);
    assert.equal(dir.body.error.code, 'invalid_path');
  });

  it('refuses variables that would change a prototype', async () => {
    for (const raw of [
      '{"id":"r-proto1","composition_dir":"compositions/smoke","output":"renders/p/v.mp4","variables":{"__proto__":{"polluted":true}}}',
      '{"id":"r-proto2","composition_dir":"compositions/smoke","output":"renders/p/v.mp4","variables":{"a":[{"constructor":{"prototype":1}}]}}',
    ]) {
      const response = await api.request('POST', '/renders', { raw });
      assert.equal(response.status, 422, raw);
      assert.match(response.body.error.message, /must not use the key/);
    }
    const snapshot = await api.request('POST', '/snapshots', {
      raw: '{"composition_dir":"compositions/smoke","at":[1],"output_dir":"thumbs/p","variables":{"prototype":1}}',
    });
    assert.equal(snapshot.status, 422);
  });

  it('refuses a job whose composition folder does not exist, before queueing it', async () => {
    const response = await api.request('POST', '/renders', { body: renderBody('r-missing', { composition_dir: 'compositions/nope' }) });
    assert.equal(response.status, 422);
    assert.equal(response.body.error.code, 'not_found');
    assert.equal((await api.request('GET', '/renders/r-missing')).status, 404);
  });

  it('refuses a composition folder that contains a symlink (renders and snapshots)', async () => {
    const dir = path.join(media.mediaRoot, 'compositions', 'linked');
    await cp(path.join(media.mediaRoot, 'compositions', 'smoke'), dir, { recursive: true });
    await mkdir(path.join(dir, 'assets'), { recursive: true });
    await symlink('/etc/hostname', path.join(dir, 'assets', 'logo.png'));

    const render = await api.request('POST', '/renders', { body: renderBody('r-linked', { composition_dir: 'compositions/linked' }) });
    assert.equal(render.status, 422);
    assert.equal(render.body.error.code, 'path_escape');
    assert.match(render.body.error.message, /must not contain symlinks \(found assets\/logo\.png\)/);
    const snapshot = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/linked', at: [1], output_dir: 'thumbs/linked' } });
    assert.equal(snapshot.status, 422);
    assert.deepEqual((await readCalls(callsFile)).filter((call) => call.args[0] !== '--version'), []);
  });

  it('allows workers > 1 only for compositions of at most 120 s (decision 86)', async () => {
    const short = await api.request('POST', '/renders', { body: renderBody('r-w-short', { workers: 2 }) });
    assert.equal(short.status, 202, JSON.stringify(short.body));
    await finished(api, 'r-w-short');

    const exact = await compositionWithDuration(media, 'two-minutes', ' data-duration="120"');
    assert.equal((await api.request('POST', '/renders', { body: renderBody('r-w-120', { composition_dir: exact, workers: 2 }) })).status, 202);
    await finished(api, 'r-w-120');

    const long = await compositionWithDuration(media, 'long', ' data-duration="121"');
    const missing = await compositionWithDuration(media, 'no-duration', '');
    for (const [id, dir] of [['r-w-long', long], ['r-w-missing', missing]]) {
      const response = await api.request('POST', '/renders', { body: renderBody(id, { composition_dir: dir, workers: 3 }) });
      assert.equal(response.status, 422, id);
      assert.equal(response.body.error.code, 'workers_not_allowed');
      assert.equal((await api.request('GET', `/renders/${id}`)).status, 404, 'nothing queued');
    }

    const oneWorker = await api.request('POST', '/renders', { body: renderBody('r-w-long1', { composition_dir: long }) });
    assert.equal(oneWorker.status, 202);
    assert.equal((await finished(api, 'r-w-long1')).status, 'done');
  });

  it('answers 404 for unknown ids and endpoints, including /ffmpeg', async () => {
    assert.equal((await api.request('GET', '/renders/unknown-id')).status, 404);
    assert.equal((await api.request('GET', '/renders/..%2F..%2Fetc')).status, 404);
    const ffmpeg = await api.request('POST', '/ffmpeg', { body: { args: ['-i', 'x'] } });
    assert.equal(ffmpeg.status, 404);
    assert.equal((await api.request('DELETE', '/renders')).status, 405);
    assert.deepEqual((await readCalls(callsFile)).filter((call) => call.tool !== 'hyperframes' || call.args[0] !== '--version'), []);
  });

  it('refuses bodies over 1 MB and invalid JSON', async () => {
    const big = JSON.stringify(renderBody('r-big', { variables: { blob: 'x'.repeat(1024 * 1024) } }));
    assert.equal((await api.request('POST', '/renders', { raw: big })).status, 413);
    assert.equal((await api.request('POST', '/renders', { raw: '{"id":' })).status, 400);
    assert.equal((await api.request('POST', '/renders', { raw: '[1,2]' })).status, 400);
  });

  it('answers 413 to a chunked body over 1 MB and closes the connection', async () => {
    const outcome = await new Promise((resolve, reject) => {
      const req = httpRequest({
        host: '127.0.0.1',
        port: api.port,
        method: 'POST',
        path: '/renders',
        headers: { 'x-renderer-token': 'test-token-0123456789abcdef', 'content-type': 'application/json', 'transfer-encoding': 'chunked' },
      });
      let response = null;
      req.on('error', (error) => (response ? resolve({ status: response.statusCode, closed: true, error: error.code }) : reject(error)));
      req.on('response', (res) => {
        response = res;
        res.resume();
        res.on('close', () => resolve({ status: res.statusCode, connection: res.headers.connection, closed: true }));
      });
      // Keeps sending well past the limit and never ends the body: only the server can stop it.
      const chunk = Buffer.alloc(64 * 1024, 'x');
      let sent = 0;
      const pump = () => {
        while (sent < 8 * 1024 * 1024 && !req.destroyed) {
          sent += chunk.length;
          if (!req.write(chunk)) {
            req.once('drain', pump);
            return;
          }
        }
      };
      req.write('{"id":"r-chunked","blob":"');
      pump();
    });
    assert.equal(outcome.status, 413);
    assert.equal(outcome.closed, true);
    // The service still answers afterwards.
    assert.equal((await api.request('GET', '/health', { token: null })).status, 200);
  });

  it('answers a render submit with 500 and keeps the id free when the status cannot be written', async () => {
    const original = api.service.queue.writeStatus.bind(api.service.queue);
    api.service.queue.writeStatus = async () => {
      throw new Error('disk full');
    };
    const refused = await api.request('POST', '/renders', { body: renderBody('r-persist') });
    assert.equal(refused.status, 500);
    assert.equal(refused.body.error.code, 'internal_error');
    assert.equal((await api.request('GET', '/renders/r-persist')).status, 404);

    api.service.queue.writeStatus = original;
    assert.equal((await api.request('POST', '/renders', { body: renderBody('r-persist') })).status, 202);
    assert.equal((await finished(api, 'r-persist')).status, 'done');
  });

  it('fails a render that would write through a symlink created at the output while it ran', async () => {
    process.env.FAKE_HF_SLEEP_MS = '800';
    const pidFile = path.join(media.base, `pid-${Date.now()}`);
    process.env.FAKE_PID_FILE = pidFile;
    // A target inside MEDIA_ROOT: only the symlink check stands between the render and this file.
    const victim = path.join(media.mediaRoot, 'compositions', 'keep.mp4');
    await writeFile(victim, 'untouched');

    assert.equal((await api.request('POST', '/renders', { body: renderBody('r-symlink') })).status, 202);
    await waitFor(async () => readFile(pidFile, 'utf8').then(Boolean, () => false));
    await symlink(victim, path.join(media.mediaRoot, 'renders', 'r-symlink', 'video.mp4'));

    const failed = await finished(api, 'r-symlink');
    assert.equal(failed.status, 'failed');
    assert.equal(failed.error, 'output must not be a symlink');
    assert.equal(await readFile(victim, 'utf8'), 'untouched');
  });

  it('fails a render when MEDIA_ROOT or the temp dir lacks free space, and refuses snapshots with 507', async () => {
    await api.close();
    api = await startService(media, { minFreeGb: 10 });
    api.service.hyperframes.measureFree = async (dir) => (dir === tmpdir() ? 2 * 1024 ** 3 : 50 * 1024 ** 3);

    await api.request('POST', '/renders', { body: renderBody('r-disk-tmp') });
    const tempFailed = await finished(api, 'r-disk-tmp');
    assert.equal(tempFailed.status, 'failed');
    assert.equal(tempFailed.error, 'not enough free disk space on the temp dir: 2.0 GB free, at least 10 GB required (RENDER_MIN_FREE_GB)');

    api.service.hyperframes.measureFree = async () => 1024 ** 3;
    await api.request('POST', '/renders', { body: renderBody('r-disk-media') });
    assert.match((await finished(api, 'r-disk-media')).error, /^not enough free disk space on MEDIA_ROOT: 1\.0 GB free/);

    const snapshot = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/disk' } });
    assert.equal(snapshot.status, 507);
    assert.equal(snapshot.body.error.code, 'insufficient_storage');
    assert.equal((await readCalls(callsFile)).filter((call) => ['render', 'snapshot'].includes(call.args[0])).length, 0);
  });

  it('takes snapshots synchronously and returns paths relative to MEDIA_ROOT', async () => {
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [0.5, 1.5], output_dir: 'thumbs/v1' } });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.deepEqual(response.body, { paths: ['thumbs/v1/at-0.5s.png', 'thumbs/v1/at-1.5s.png'] });
    const seenDir = await readFile(path.join(media.mediaRoot, 'thumbs', 'v1', 'seen-dir.txt'), 'utf8');
    assert.equal(seenDir, path.join(media.mediaRoot, 'compositions', 'smoke'));
    const call = (await readCalls(callsFile)).find((entry) => entry.args[0] === 'snapshot');
    assert.equal(argValue(call.args, '--at'), '0.5,1.5');
    assert.equal(argValue(call.args, '--output'), path.join(media.mediaRoot, 'thumbs', 'v1'));
  });

  it('replaces a symlink sitting at a still name instead of writing through it', async () => {
    const outputDir = path.join(media.mediaRoot, 'thumbs', 'sym');
    await mkdir(outputDir, { recursive: true });
    const outside = path.join(media.base, 'outside.png');
    await writeFile(outside, 'untouched');
    await symlink(outside, path.join(outputDir, 'at-1s.png'));

    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/sym' } });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.equal(await readFile(outside, 'utf8'), 'untouched');
    assert.equal(await readFile(path.join(outputDir, 'at-1s.png'), 'utf8'), 'fake png');
  });

  it('applies snapshot variables through a staged copy that is removed afterwards', async () => {
    const response = await api.request('POST', '/snapshots', {
      body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/v2', variables: { title: 'Capa' } },
    });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    const seen = await readFile(path.join(media.mediaRoot, 'thumbs', 'v2', 'seen-index.html'), 'utf8');
    assert.ok(seen.includes('{"title":"Capa"}'));
    const seenDir = await readFile(path.join(media.mediaRoot, 'thumbs', 'v2', 'seen-dir.txt'), 'utf8');
    assert.ok(seenDir.startsWith(path.join(media.mediaRoot, 'renders', '.staging')));
    await assert.rejects(stat(seenDir));
    const original = await readFile(path.join(media.mediaRoot, 'compositions', 'smoke', 'index.html'), 'utf8');
    assert.ok(!original.includes('__hfVariables ='));
  });

  it('removes the staged copy when a snapshot with variables fails', async () => {
    process.env.FAKE_HF_MODE = 'fail';
    const response = await api.request('POST', '/snapshots', {
      body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/v-fail', variables: { title: 'Capa' } },
    });
    assert.equal(response.status, 500);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
  });

  it('reports a failed snapshot with its output tail', async () => {
    process.env.FAKE_HF_MODE = 'fail';
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/v3' } });
    assert.equal(response.status, 500);
    assert.equal(response.body.error.code, 'snapshot_failed');
    assert.deepEqual(response.body.error.log_tail, ['Error: snapshot failed']);
  });

  it('refuses snapshot paths that escape MEDIA_ROOT', async () => {
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: '../thumbs' } });
    assert.equal(response.status, 422);
    assert.equal(response.body.error.code, 'path_escape');
  });

  it('answers 503 with Retry-After while SNAPSHOT_CONCURRENCY snapshots run', async () => {
    const pidFile = path.join(media.base, `pid-${Date.now()}`);
    process.env.FAKE_PID_FILE = pidFile;
    process.env.FAKE_HF_SLEEP_MS = '1500';
    const first = api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/busy1' } });
    await waitFor(async () => readFile(pidFile, 'utf8').then(Boolean, () => false));

    const busy = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/busy2' } });
    assert.equal(busy.status, 503);
    assert.equal(busy.body.error.code, 'busy');
    assert.equal(busy.headers.get('retry-after'), '5');

    assert.equal((await first).status, 200);
    process.env.FAKE_HF_SLEEP_MS = '0';
    assert.equal((await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/busy3' } })).status, 200);
  });

  it('cancels a snapshot (kills its process) when the client disconnects, and frees the slot', async () => {
    const pidFile = path.join(media.base, `pid-${Date.now()}`);
    process.env.FAKE_PID_FILE = pidFile;
    process.env.FAKE_HF_SLEEP_MS = '20000';
    const controller = new AbortController();
    const pending = api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/gone' }, signal: controller.signal });
    const pid = Number(await waitFor(async () => readFile(pidFile, 'utf8').catch(() => '')));
    controller.abort();
    await assert.rejects(pending);

    await waitFor(async () => !(await isAlive(pid)), 5000);
    process.env.FAKE_HF_SLEEP_MS = '0';
    const next = await waitFor(async () => {
      const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/after' } });
      return response.status === 200 ? response : null;
    }, 5000);
    assert.deepEqual(next.body.paths, ['thumbs/after/at-1s.png']);
  });

  it('does not cut a snapshot that takes longer than the request timeout', async () => {
    await api.close();
    api = await startService(media, { requestTimeoutMs: 400 });
    process.env.FAKE_HF_SLEEP_MS = '1200';
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [1], output_dir: 'thumbs/slow' } });
    assert.equal(response.status, 200, JSON.stringify(response.body));
  });
});

describe('/health with a missing tool', () => {
  it('answers 503 with ok false and reuses the result for 60 s', async () => {
    const media = await makeMediaRoot();
    const callsFile = path.join(media.base, 'calls.jsonl');
    process.env.FAKE_CALLS_FILE = callsFile;
    const api = await startService(media, { commands: { ...testConfig(media).commands, chromium: ['/nonexistent/chrome-headless-shell'] } });
    try {
      const first = await api.request('GET', '/health', { token: null });
      assert.equal(first.status, 503);
      assert.deepEqual(first.body, {
        ok: false,
        hyperframes: '0.10.15',
        ffmpeg: 'n8.0.1-fake',
        chromium: null,
        remotion: '4.0.548',
        remotion_bundle: FAKE_BUNDLE_SHA,
        remotion_bundle_stale: null,
        remotion_ok: false,
        remotion_problem: 'chrome-headless-shell not available',
        clip_fit: await clipFitHash(),
        dotlottie: FAKE_DOTLOTTIE_VERSION,
        three: FAKE_THREE_VERSION,
      });
      assert.equal((await api.request('GET', '/health', { token: null })).status, 503);
      const versionCalls = (await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === '--version');
      assert.equal(versionCalls.length, 1, 'the second call is served from the cache');

      const later = Date.now() + 61_000;
      api.service.hyperframes.now = () => later;
      await api.request('GET', '/health', { token: null });
      assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === '--version').length, 2, 'asked again after 60 s');
    } finally {
      delete process.env.FAKE_CALLS_FILE;
      await api.close();
      await media.cleanup();
    }
  });
});

describe('restart', () => {
  it('a job running when the service stops is failed (interrompido) after the restart, without leftovers', async () => {
    const media = await makeMediaRoot();
    process.env.FAKE_HF_MODE = 'slow';
    try {
      const first = await startService(media);
      await first.request('POST', '/renders', { body: renderBody('r-restart') });
      await waitFor(async () => (await first.request('GET', '/renders/r-restart')).body.status === 'running');
      // Simulates a crash: the HTTP server goes away without the queue updating the status file, and the
      // render's partial output stays behind.
      first.service.server.close();
      first.service.queue.persist = async () => {};
      const work = path.join(media.mediaRoot, 'renders', '.service', 'r-restart', 'work');
      await first.service.queue.shutdown();
      await mkdir(work, { recursive: true });
      await writeFile(path.join(work, 'output.mp4'), 'partial');
      await mkdir(path.join(media.mediaRoot, 'renders', '.staging', 'left-over'), { recursive: true });

      process.env.FAKE_HF_MODE = 'ok';
      const second = await startService(media);
      const status = await second.request('GET', '/renders/r-restart');
      assert.equal(status.body.status, 'failed');
      assert.match(status.body.error, /^interrompido/);
      await assert.rejects(stat(work));
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
      await second.close();
    } finally {
      delete process.env.FAKE_HF_MODE;
      await media.cleanup();
    }
  });
});
