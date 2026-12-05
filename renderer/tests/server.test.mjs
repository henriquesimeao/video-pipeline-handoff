import assert from 'node:assert/strict';
import { readFile, stat } from 'node:fs/promises';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { makeMediaRoot, readCalls, startService, waitFor } from './support/helpers.mjs';

const renderBody = (id, extra = {}) => ({
  id,
  composition_dir: 'compositions/smoke',
  output: `renders/${id}/video.mp4`,
  ...extra,
});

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
    delete process.env.FAKE_CALLS_FILE;
    delete process.env.FAKE_HF_MODE;
  });

  it('GET /health needs no token and reports the versions', async () => {
    const response = await api.request('GET', '/health', { token: null });
    assert.equal(response.status, 200);
    assert.deepEqual(response.body, { ok: true, hyperframes: '0.10.15', ffmpeg: 'n8.0.1-fake', chromium: 'Chromium 149.0.7827.0' });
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

    const done = await waitFor(async () => {
      const response = await api.request('GET', '/renders/r-ok');
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    });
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
    assert.ok(render.args.includes('--variables-file'));
    assert.ok(!render.args.join(' ').includes('Olá'), 'variables never go on the command line');
    assert.match(render.args[render.args.indexOf('--output') + 1], /\.video\.r-ok\.partial\.mp4$/);

    const persisted = JSON.parse(await readFile(path.join(media.mediaRoot, 'renders', 'r-ok', 'status.json'), 'utf8'));
    assert.equal(persisted.status, 'done');
  });

  it('is idempotent: the same id returns the current status and renders once', async () => {
    assert.equal((await api.request('POST', '/renders', { body: renderBody('r-same') })).status, 202);
    await waitFor(async () => (await api.request('GET', '/renders/r-same')).body.status === 'done');
    const again = await api.request('POST', '/renders', { body: renderBody('r-same', { fps: 60 }) });
    assert.equal(again.status, 200);
    assert.equal(again.body.status, 'done');
    assert.equal((await readCalls(callsFile)).filter((call) => call.args[0] === 'render').length, 1);
  });

  it('marks a failed render with the error and leaves no output', async () => {
    process.env.FAKE_HF_MODE = 'fail';
    await api.request('POST', '/renders', { body: renderBody('r-fail') });
    const failed = await waitFor(async () => {
      const response = await api.request('GET', '/renders/r-fail');
      return response.body.status === 'failed' ? response.body : null;
    });
    assert.match(failed.error, /hyperframes render: exit 3 — Error: composition failed to load/);
    assert.equal(failed.log_tail.at(-1), 'Error: composition failed to load');
    await assert.rejects(stat(path.join(media.mediaRoot, 'renders', 'r-fail', 'video.mp4')));
  });

  it('fails a render that writes no file', async () => {
    process.env.FAKE_HF_MODE = 'empty';
    await api.request('POST', '/renders', { body: renderBody('r-empty') });
    const failed = await waitFor(async () => {
      const response = await api.request('GET', '/renders/r-empty');
      return response.body.status === 'failed' ? response.body : null;
    });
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

  it('refuses a job whose composition folder does not exist, before queueing it', async () => {
    const response = await api.request('POST', '/renders', { body: renderBody('r-missing', { composition_dir: 'compositions/nope' }) });
    assert.equal(response.status, 422);
    assert.equal(response.body.error.code, 'not_found');
    assert.equal((await api.request('GET', '/renders/r-missing')).status, 404);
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

  it('takes snapshots synchronously and returns paths relative to MEDIA_ROOT', async () => {
    const response = await api.request('POST', '/snapshots', { body: { composition_dir: 'compositions/smoke', at: [0.5, 1.5], output_dir: 'thumbs/v1' } });
    assert.equal(response.status, 200, JSON.stringify(response.body));
    assert.deepEqual(response.body, { paths: ['thumbs/v1/at-0.5s.png', 'thumbs/v1/at-1.5s.png'] });
    const seenDir = await readFile(path.join(media.mediaRoot, 'thumbs', 'v1', 'seen-dir.txt'), 'utf8');
    assert.equal(seenDir, path.join(media.mediaRoot, 'compositions', 'smoke'));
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
});

describe('restart', () => {
  it('a job running when the service stops is failed (interrompido) after the restart', async () => {
    const media = await makeMediaRoot();
    process.env.FAKE_HF_MODE = 'slow';
    try {
      const first = await startService(media);
      await first.request('POST', '/renders', { body: renderBody('r-restart') });
      await waitFor(async () => (await first.request('GET', '/renders/r-restart')).body.status === 'running');
      // Simulates a crash: the HTTP server goes away without the queue updating the status file.
      first.service.server.close();
      first.service.queue.persist = async () => {};
      await first.service.queue.shutdown();

      process.env.FAKE_HF_MODE = 'ok';
      const second = await startService(media);
      const status = await second.request('GET', '/renders/r-restart');
      assert.equal(status.body.status, 'failed');
      assert.match(status.body.error, /^interrompido/);
      await second.close();
    } finally {
      delete process.env.FAKE_HF_MODE;
      await media.cleanup();
    }
  });
});
