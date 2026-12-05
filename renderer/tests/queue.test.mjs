import assert from 'node:assert/strict';
import { mkdir, mkdtemp, readdir, readFile, rm, stat, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';
import { INTERRUPTED, RenderQueue } from '../lib/queue.mjs';

function request(id) {
  return { id, output: `renders/${id}/video.mp4` };
}

const quiet = { error: () => {} };

describe('RenderQueue', () => {
  let serviceDir;
  let stagingDir;

  beforeEach(async () => {
    const base = await mkdtemp(path.join(tmpdir(), 'queue-'));
    serviceDir = path.join(base, 'renders', '.service');
    stagingDir = path.join(base, 'renders', '.staging');
    await mkdir(serviceDir, { recursive: true });
  });

  afterEach(() => rm(path.dirname(path.dirname(serviceDir)), { recursive: true, force: true }));

  const statusOnDisk = async (id) => JSON.parse(await readFile(path.join(serviceDir, id, 'status.json'), 'utf8'));

  it('runs jobs in FIFO order with the configured concurrency', async () => {
    const order = [];
    let running = 0;
    let maxRunning = 0;
    const queue = new RenderQueue({
      serviceDir,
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
    const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async (job) => { runs += 1; return { output: job.output, duration_ms: null, size_bytes: 1 }; } });

    const [first, second] = await Promise.all([queue.submit(request('same')), queue.submit(request('same'))]);
    await queue.drain();
    const third = await queue.submit(request('same'));

    assert.deepEqual([first.created, second.created].sort(), [false, true]);
    assert.equal(third.created, false);
    assert.equal(third.status.status, 'done');
    assert.equal(runs, 1);
  });

  it('is idempotent for concurrent submits with a slow validation', async () => {
    let runs = 0;
    const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async (job) => { runs += 1; return { output: job.output, duration_ms: null, size_bytes: 1 }; } });
    const validate = () => new Promise((resolve) => setTimeout(resolve, 20));

    const results = await Promise.all([1, 2, 3].map(() => queue.submit(request('slow-validate'), validate)));
    await queue.drain();

    assert.equal(results.filter((result) => result.created).length, 1);
    assert.equal(runs, 1);
  });

  it('persists the status to <serviceDir>/<id>/status.json and reads it after a restart', async () => {
    const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async (job) => ({ output: job.output, duration_ms: 3000, size_bytes: 42 }) });
    await queue.submit(request('kept'));
    await queue.drain();

    const onDisk = await statusOnDisk('kept');
    assert.equal(onDisk.status, 'done');
    assert.equal(onDisk.duration_ms, 3000);
    assert.equal(onDisk.request, undefined);

    const restarted = new RenderQueue({ serviceDir, concurrency: 1, run: async () => assert.fail('must not run again') });
    assert.equal((await restarted.get('kept')).size_bytes, 42);
    assert.equal((await restarted.submit(request('kept'))).created, false);
  });

  it('serialises status writes: the final state wins over many concurrent progress writes', async () => {
    const queue = new RenderQueue({
      serviceDir,
      concurrency: 1,
      persistIntervalMs: 0,
      run: async (job, hooks) => {
        for (let step = 1; step <= 200; step += 1) {
          hooks.progress(step / 400);
        }
        return { output: job.output, duration_ms: 3000, size_bytes: 7 };
      },
    });
    // Slow and uneven writes: without the chain, a progress write would often land after the final one.
    const writeStatus = queue.writeStatus.bind(queue);
    let writes = 0;
    queue.writeStatus = async (id, status) => {
      writes += 1;
      await new Promise((resolve) => setTimeout(resolve, status.status === 'done' ? 0 : Math.floor(Math.random() * 5)));
      return writeStatus(id, status);
    };

    await queue.submit(request('busy'));
    await queue.drain();

    assert.ok(writes > 100, `progress was written (${writes} writes)`);
    const onDisk = await statusOnDisk('busy');
    assert.equal(onDisk.status, 'done');
    assert.equal(onDisk.progress, 1);
    assert.deepEqual((await readdir(path.join(serviceDir, 'busy'))).filter((name) => name.endsWith('.tmp')), []);
  });

  it('writes the final state to disk before memory changes, then drops the job from memory', async () => {
    const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async (job) => ({ output: job.output, duration_ms: 1, size_bytes: 1 }) });
    const writeStatus = queue.writeStatus.bind(queue);
    let memoryDuringFinalWrite = null;
    queue.writeStatus = async (id, status) => {
      if (status.status === 'done') {
        memoryDuringFinalWrite = queue.jobs.get(id)?.status;
      }
      return writeStatus(id, status);
    };

    await queue.submit(request('ordered'));
    await queue.drain();

    assert.equal(memoryDuringFinalWrite, 'running');
    assert.equal(queue.jobs.has('ordered'), false, 'finished jobs are served from status.json');
    assert.equal((await queue.get('ordered')).status, 'done');
  });

  it('keeps a finished job in memory (without its request) when its final write fails', async () => {
    const queue = new RenderQueue({ serviceDir, concurrency: 1, logger: quiet, run: async (job) => ({ output: job.output, duration_ms: 1, size_bytes: 1 }) });
    const writeStatus = queue.writeStatus.bind(queue);
    queue.writeStatus = async (id, status) => {
      if (status.status === 'done') {
        throw new Error('disk full');
      }
      return writeStatus(id, status);
    };

    await queue.submit(request('unsaved'));
    await queue.drain();

    assert.equal((await queue.get('unsaved')).status, 'done');
    assert.equal(queue.jobs.get('unsaved').request, undefined);
  });

  it('frees the id and queues nothing when the first status write fails', async () => {
    let runs = 0;
    const queue = new RenderQueue({ serviceDir, concurrency: 1, run: async (job) => { runs += 1; return { output: job.output, duration_ms: 1, size_bytes: 1 }; } });
    const writeStatus = queue.writeStatus.bind(queue);
    queue.writeStatus = async () => {
      throw new Error('disk full');
    };

    await assert.rejects(queue.submit(request('refused')), /disk full/);
    assert.equal(await queue.get('refused'), null);
    assert.equal(queue.pending.length, 0);

    queue.writeStatus = writeStatus;
    assert.equal((await queue.submit(request('refused'))).created, true);
    await queue.drain();
    assert.equal(runs, 1);
  });

  it('after a restart: fails queued/running jobs, removes work folders and temporary files, empties staging', async () => {
    for (const [id, status] of [['was-running', 'running'], ['was-queued', 'queued'], ['was-done', 'done']]) {
      await mkdir(path.join(serviceDir, id, 'work'), { recursive: true });
      await writeFile(path.join(serviceDir, id, 'status.json'), JSON.stringify({ id, status }));
      await writeFile(path.join(serviceDir, id, 'work', 'output.mp4'), 'partial');
      await writeFile(path.join(serviceDir, id, 'status.json.0a1b.tmp'), '{');
    }
    await mkdir(path.join(stagingDir, 'abandoned'), { recursive: true });
    await writeFile(path.join(stagingDir, 'abandoned', 'index.html'), 'x');

    const queue = new RenderQueue({ serviceDir, stagingDir, concurrency: 1, run: async () => ({}) });
    assert.equal(await queue.recover(), 2);
    assert.equal((await queue.get('was-running')).status, 'failed');
    assert.equal((await queue.get('was-running')).error, INTERRUPTED);
    assert.equal((await queue.get('was-queued')).status, 'failed');
    assert.equal((await queue.get('was-done')).status, 'done');
    for (const id of ['was-running', 'was-queued', 'was-done']) {
      await assert.rejects(stat(path.join(serviceDir, id, 'work')));
      assert.deepEqual(await readdir(path.join(serviceDir, id)), ['status.json']);
    }
    assert.deepEqual(await readdir(stagingDir), []);
  });

  it('records the error and output tail of a failed job', async () => {
    const queue = new RenderQueue({
      serviceDir,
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
      serviceDir,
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
    assert.equal((await statusOnDisk('waiting')).status, 'failed');
  });
});
