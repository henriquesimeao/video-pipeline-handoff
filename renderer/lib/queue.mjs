import { mkdir, readdir, readFile, rename, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { validId } from './args.mjs';

export const STATUS_FILE = 'status.json';
export const INTERRUPTED = 'interrompido: o serviço de render reiniciou durante o job';
const PERSIST_INTERVAL_MS = 2000;

/**
 * Render jobs: in-memory FIFO with at most `concurrency` running. `id` is idempotent: submitting a known id
 * (in memory or on disk) returns its current status and starts nothing.
 *
 * Status is persisted to `<MEDIA_ROOT>/renders/<id>/status.json` on every state change (progress at most
 * every 2 s), so it survives a restart. {@link RenderQueue.recover} marks jobs that were `queued` or `running`
 * when the service stopped as `failed` (“interrompido”): the queue itself lives in memory.
 */
export class RenderQueue {
  /**
   * @param {{rendersDir: string, concurrency: number, run: (job: object, hooks: {signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}) => Promise<{output: string, duration_ms: number|null, size_bytes: number|null}>, now?: () => Date}} options
   */
  constructor({ rendersDir, concurrency, run, now = () => new Date() }) {
    this.rendersDir = rendersDir;
    this.concurrency = concurrency;
    this.run = run;
    this.now = now;
    /** @type {Map<string, object>} */
    this.jobs = new Map();
    this.pending = [];
    this.running = new Map();
    this.idle = Promise.resolve();
    this.lastPersist = new Map();
  }

  statusPath(id) {
    return path.join(this.rendersDir, id, STATUS_FILE);
  }

  async persist(job) {
    const file = this.statusPath(job.id);
    await mkdir(path.dirname(file), { recursive: true });
    const temporary = `${file}.${process.pid}.tmp`;
    await writeFile(temporary, JSON.stringify(publicStatus(job), null, 2) + '\n');
    await rename(temporary, file);
    this.lastPersist.set(job.id, Date.now());
  }

  async load(id) {
    try {
      const data = JSON.parse(await readFile(this.statusPath(id), 'utf8'));
      return data && data.id === id ? data : null;
    } catch {
      return null;
    }
  }

  /**
   * Marks persisted `queued`/`running` jobs as failed (the service restarted). Returns how many changed.
   */
  async recover() {
    let entries = [];
    try {
      entries = await readdir(this.rendersDir, { withFileTypes: true });
    } catch (error) {
      if (error.code === 'ENOENT') {
        return 0;
      }
      throw error;
    }
    let changed = 0;
    for (const entry of entries) {
      if (!entry.isDirectory() || !validId(entry.name)) {
        continue;
      }
      const job = await this.load(entry.name);
      if (job && (job.status === 'running' || job.status === 'queued')) {
        await this.persist({ ...job, status: 'failed', error: INTERRUPTED, finished_at: this.now().toISOString() });
        changed += 1;
      }
    }

    return changed;
  }

  /**
   * @param {object} request parsed render request
   * @param {(request: object) => Promise<void>} [validate] runs only for a new id, before it is queued
   *   (e.g. the composition exists); its error is thrown to the caller and nothing is queued
   * @returns {Promise<{created: boolean, status: object}>}
   */
  async submit(request, validate) {
    let known = this.jobs.get(request.id);
    if (!known) {
      const persisted = await this.load(request.id);
      if (!persisted && validate) {
        await validate(request);
      }
      // Re-read the map: another submit of the same id may have run meanwhile.
      known = this.jobs.get(request.id) ?? persisted;
    }
    if (known) {
      return { created: false, status: publicStatus(known) };
    }
    const job = {
      id: request.id,
      status: 'queued',
      progress: 0,
      output: request.output,
      duration_ms: null,
      size_bytes: null,
      error: null,
      log_tail: [],
      created_at: this.now().toISOString(),
      started_at: null,
      finished_at: null,
      request,
    };
    this.jobs.set(job.id, job);
    await this.persist(job);
    this.pending.push(job);
    this.pump();

    return { created: true, status: publicStatus(job) };
  }

  async get(id) {
    const job = this.jobs.get(id) ?? await this.load(id);

    return job ? publicStatus(job) : null;
  }

  pump() {
    while (this.running.size < this.concurrency && this.pending.length > 0) {
      const job = this.pending.shift();
      const controller = new AbortController();
      const done = this.execute(job, controller.signal).finally(() => {
        this.running.delete(job.id);
        this.pump();
      });
      this.running.set(job.id, { controller, done });
    }
  }

  async execute(job, signal) {
    job.status = 'running';
    job.started_at = this.now().toISOString();
    await this.persist(job).catch(() => {});

    const hooks = {
      signal,
      progress: (value) => {
        job.progress = Math.max(job.progress ?? 0, Math.min(1, value));
        if (Date.now() - (this.lastPersist.get(job.id) ?? 0) >= PERSIST_INTERVAL_MS) {
          this.persist(job).catch(() => {});
        }
      },
      log: (tail) => {
        job.log_tail = tail;
      },
    };

    try {
      const result = await this.run(job.request, hooks);
      Object.assign(job, { status: 'done', progress: 1, error: null }, result);
    } catch (error) {
      job.status = 'failed';
      job.error = signal.aborted ? INTERRUPTED : String(error?.message ?? error).slice(0, 1000);
      if (Array.isArray(error?.tail)) {
        job.log_tail = error.tail;
      }
    }
    job.finished_at = this.now().toISOString();
    await this.persist(job).catch(() => {});
  }

  /**
   * Resolves when nothing is queued or running (tests).
   */
  async drain() {
    while (this.running.size > 0 || this.pending.length > 0) {
      await Promise.all([...this.running.values()].map((entry) => entry.done));
    }
  }

  /**
   * Stops running jobs (their children are killed) and marks queued ones as interrupted.
   */
  async shutdown() {
    for (const job of this.pending.splice(0)) {
      Object.assign(job, { status: 'failed', error: INTERRUPTED, finished_at: this.now().toISOString() });
      await this.persist(job).catch(() => {});
    }
    for (const entry of this.running.values()) {
      entry.controller.abort();
    }
    await Promise.all([...this.running.values()].map((entry) => entry.done));
  }
}

/**
 * The status answered by `GET /renders/{id}` (without the internal request).
 */
export function publicStatus(job) {
  const { request: _request, ...status } = job;

  return {
    id: status.id,
    status: status.status,
    progress: status.progress ?? null,
    output: status.output ?? null,
    duration_ms: status.duration_ms ?? null,
    size_bytes: status.size_bytes ?? null,
    error: status.error ?? null,
    log_tail: status.log_tail ?? [],
    created_at: status.created_at ?? null,
    started_at: status.started_at ?? null,
    finished_at: status.finished_at ?? null,
  };
}
