import assert from 'node:assert/strict';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';
import { INTERRUPTED, RenderQueue } from '../lib/queue.mjs';

function request(id) {
  return { id, output: `renders/${id}/video.mp4` };
}

describe('RenderQueue', () => {
  let rendersDir;

  beforeEach(async () => {
    rendersDir = path.join(await mkdtemp(path.join(tmpdir(), 'queue-')), 'renders');
    await mkdir(rendersDir);
  });

  afterEach(() => rm(path.dirname(rendersDir), { recursive: true, force: true }));

  it('runs jobs in FIFO order with the configured concurrency', async () => {
    const order = [];
    let running = 0;
    let maxRunning = 0;
    const queue = new RenderQueue({
      rendersDir,
      concurrency: 2,
      run: async (job) => {
        running += 1;
        maxRunning = Math.max(maxRunning, running);
        order.push(job.id);
        await new Promise((resolve) => setTimeout(resolve, 30));
        running -= 1;
        return { output: job.output, duration_ms: 3000, size_bytes: 10 };
      },
    });
    for (const id of ['a', 'b', 'c', 'd', 'e']) {
      await queue.submit(request(id));
    }
    await queue.drain();

    assert.deepEqual(order, ['a', 'b', 'c', 'd', 'e']);
    assert.equal(maxRunning, 2);
    assert.equal((await queue.get('e')).status, 'done');
  });

  it('is idempotent by id, also for concurrent submits', async () => {
    let runs = 0;
    const queue = new RenderQueue({ rendersDir, concurrency: 1, run: async (job) => { runs += 1; return { output: job.output, duration_ms: null, size_bytes: 1 }; } });

    const [first, second] = await Promise.all([queue.submit(request('same')), queue.submit(request('same'))]);
    await queue.drain();
    const third = await queue.submit(request('same'));

    assert.deepEqual([first.created, second.created].sort(), [false, true]);
    assert.equal(third.created, false);
    assert.equal(third.status.status, 'done');
    assert.equal(runs, 1);
  });

  it('persists the status to renders/<id>/status.json and reads it after a restart', async () => {
    const queue = new RenderQueue({ rendersDir, concurrency: 1, run: async (job) => ({ output: job.output, duration_ms: 3000, size_bytes: 42 }) });
    await queue.submit(request('kept'));
    await queue.drain();

    const onDisk = JSON.parse(await readFile(path.join(rendersDir, 'kept', 'status.json'), 'utf8'));
    assert.equal(onDisk.status, 'done');
    assert.equal(onDisk.duration_ms, 3000);
    assert.equal(onDisk.request, undefined);

    const restarted = new RenderQueue({ rendersDir, concurrency: 1, run: async () => assert.fail('must not run again') });
    assert.equal((await restarted.get('kept')).size_bytes, 42);
    assert.equal((await restarted.submit(request('kept'))).created, false);
  });

  it('marks jobs running or queued at restart as failed (interrompido)', async () => {
    for (const [id, status] of [['was-running', 'running'], ['was-queued', 'queued'], ['was-done', 'done']]) {
      await mkdir(path.join(rendersDir, id));
      await writeFile(path.join(rendersDir, id, 'status.json'), JSON.stringify({ id, status }));
    }
    await mkdir(path.join(rendersDir, '.staging'));

    const queue = new RenderQueue({ rendersDir, concurrency: 1, run: async () => ({}) });
    assert.equal(await queue.recover(), 2);
    assert.equal((await queue.get('was-running')).status, 'failed');
    assert.equal((await queue.get('was-running')).error, INTERRUPTED);
    assert.equal((await queue.get('was-queued')).status, 'failed');
    assert.equal((await queue.get('was-done')).status, 'done');
  });

  it('records the error and output tail of a failed job', async () => {
    const queue = new RenderQueue({
      rendersDir,
      concurrency: 1,
      run: async () => { throw Object.assign(new Error('hyperframes render: exit 3'), { tail: ['boom'] }); },
    });
    await queue.submit(request('broken'));
    await queue.drain();
    const status = await queue.get('broken');
    assert.equal(status.status, 'failed');
    assert.equal(status.error, 'hyperframes render: exit 3');
    assert.deepEqual(status.log_tail, ['boom']);
  });

  it('shutdown aborts running jobs and fails queued ones', async () => {
    const queue = new RenderQueue({
      rendersDir,
      concurrency: 1,
      run: (_job, { signal }) => new Promise((_resolve, reject) => {
        if (signal.aborted) {
          reject(new Error('killed'));
        }
        signal.addEventListener('abort', () => reject(new Error('killed')));
      }),
    });
    await queue.submit(request('long'));
    await queue.submit(request('waiting'));
    await queue.shutdown();

    assert.equal((await queue.get('long')).error, INTERRUPTED);
    assert.equal((await queue.get('waiting')).error, INTERRUPTED);
  });
});
