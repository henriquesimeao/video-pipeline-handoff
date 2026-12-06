import { randomUUID } from 'node:crypto';
import { mkdir, readdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { validId } from './args.mjs';
import { HttpError } from './errors.mjs';

export const STATUS_FILE = 'status.json';
/** Per-job folder (below the job's service folder) where HyperFrames writes before the MP4 is moved into place. */
export const WORK_DIR = 'work';
export const INTERRUPTED = 'interrompido: o serviço de render reiniciou durante o job';
/**
 * Longest `error` of a failed job. Room for a generated page's own messages (2 000 characters, T24b) plus the
 * prefix the service puts in front of them.
 */
export const MAX_ERROR_CHARS = 2500;
const PERSIST_INTERVAL_MS = 2000;

/**
 * Render and assembly jobs: one in-memory FIFO with at most `concurrency` running (both kinds share it: each
 * job is CPU heavy). `id` is idempotent: submitting a known id (in memory or on disk) returns its current status
 * and starts nothing; submitting it with the other kind is a 409. Jobs persisted without `kind` are renders.
 *
 * State lives in `<serviceDir>/<id>/` (`renders/.service/<id>/` below MEDIA_ROOT, a folder no request may name):
 * `status.json`, `variables.json` and the `work/` folder of the render.
 *
 * Status writes of one job run one after another on a promise chain (each to a fresh temporary file renamed
 * over `status.json`), so a late progress write can never land after the final state. Progress is written at
 * most every 2 s (measured from the start of the previous write). Final states are written to disk first and
 * only then applied in memory: once `GET` reports a job finished, `status.json` says so too. Finished jobs keep
 * no request in memory and are answered from `status.json`.
 *
 * {@link RenderQueue.recover} marks jobs that were `queued` or `running` when the service stopped as `failed`
 * (“interrompido”), removes their partial output, and empties the snapshot staging folder.
 */
export class RenderQueue {
  /**
   * @param {{serviceDir: string, stagingDir?: string|null, concurrency: number, run: (job: object, hooks: {signal: AbortSignal, progress: (value: number) => void, log: (tail: string[]) => void}) => Promise<{output: string, duration_ms: number|null, size_bytes: number|null}>, now?: () => Date, persistIntervalMs?: number, logger?: {error: (...args: unknown[]) => void}}} options
   */
  constructor({ serviceDir, stagingDir = null, concurrency, run, now = () => new Date(), persistIntervalMs = PERSIST_INTERVAL_MS, logger = console }) {
    this.serviceDir = serviceDir;
    this.stagingDir = stagingDir;
    this.concurrency = concurrency;
    this.run = run;
    this.now = now;
    this.persistIntervalMs = persistIntervalMs;
    this.logger = logger;
    /** @type {Map<string, object>} queued and running jobs (and finished ones whose final write failed) */
    this.jobs = new Map();
    this.pending = [];
    this.running = new Map();
    /** @type {Map<string, Promise<void>>} tail of each job's write chain */
    this.writes = new Map();
    this.lastPersist = new Map();
  }

  jobDir(id) {
    return path.join(this.serviceDir, id);
  }

  statusPath(id) {
    return path.join(this.jobDir(id), STATUS_FILE);
  }

  /**
   * Writes `status.json` atomically (random temporary name, then rename). Overridable in tests.
   */
  async writeStatus(id, status) {
    const file = this.statusPath(id);
    await mkdir(path.dirname(file), { recursive: true });
    const temporary = `${file}.${randomUUID()}.tmp`;
    try {
      await writeFile(temporary, JSON.stringify(status, null, 2) + '\n');
      await rename(temporary, file);
    } catch (error) {
      await rm(temporary, { force: true });
      throw error;
    }
  }

  /**
   * Queues a write of the job's status as it is now, after the job's previous writes.
   *
   * @returns {Promise<void>} settles when this write is on disk (rejects when it failed)
   */
  persist(job) {
    const id = job.id;
    const status = publicStatus(job);
    this.lastPersist.set(id, Date.now());
    const previous = this.writes.get(id) ?? Promise.resolve();
    const write = previous.catch(() => {}).then(() => this.writeStatus(id, status));
    this.writes.set(id, write);
    const forget = () => {
      if (this.writes.get(id) === write) {
        this.writes.delete(id);
      }
    };
    write.then(forget, forget);

    return write;
  }

  /**
   * Writes a final state, then applies it in memory, then forgets the request (decision: finished jobs are
   * served from disk). When the write fails, the job stays in memory (without its request) so it is still
   * answered correctly until the next restart.
   */
  async finalise(job, changes) {
    const final = { ...job, ...changes };
    let written = true;
    try {
      await this.persist(final);
    } catch (error) {
      written = false;
      this.logger.error(`[renderer] could not write the final status of ${job.id}:`, error?.message ?? error);
    }
    Object.assign(job, changes);
    delete job.request;
    if (written) {
      this.jobs.delete(job.id);
    }
    this.lastPersist.delete(job.id);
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
   * After a restart: persisted `queued`/`running` jobs become failed, every job's `work/` folder (partial
   * MP4s) is removed and the snapshot staging folder is emptied. Returns how many jobs changed.
   */
  async recover() {
    if (this.stagingDir) {
      await rm(this.stagingDir, { recursive: true, force: true });
      await mkdir(this.stagingDir, { recursive: true });
    }

    let entries = [];
    try {
      entries = await readdir(this.serviceDir, { withFileTypes: true });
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
      // Nothing runs before recover(): any work folder is a leftover of an interrupted render (HyperFrames
      // output, or a Remotion job file, Chrome profile and temporary files: the child runs with TMPDIR there).
      await rm(path.join(this.serviceDir, entry.name, WORK_DIR), { recursive: true, force: true });
      // Remotion job file of renders started before T16d (it lived next to status.json then).
      await rm(path.join(this.serviceDir, entry.name, 'remotion-job.json'), { force: true });
      for (const leftover of await readdir(path.join(this.serviceDir, entry.name)).catch(() => [])) {
        if (leftover.startsWith(`${STATUS_FILE}.`) && leftover.endsWith('.tmp')) {
          await rm(path.join(this.serviceDir, entry.name, leftover), { force: true });
        }
      }
      const job = await this.load(entry.name);
      if (job && (job.status === 'running' || job.status === 'queued')) {
        await this.persist({ ...job, status: 'failed', error: INTERRUPTED, error_code: 'interrupted', finished_at: this.now().toISOString() });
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
   * @throws when the first status write fails (nothing is queued and the id stays free)
   */
  async submit(request, validate) {
    let known = this.jobs.get(request.id);
    if (!known) {
      const persisted = await this.load(request.id);
      if (!persisted && validate) {
        await validate(request);
      }
      const afterValidation = persisted ?? await this.load(request.id);
      // Checked after the last await, right before the id is reserved below: no other submit can slip in.
      known = this.jobs.get(request.id) ?? afterValidation;
    }
    if (known) {
      if ((known.kind ?? 'render') !== (request.kind ?? 'render')) {
        throw new HttpError(409, 'id_conflict', `id ${request.id} is already used by a ${known.kind ?? 'render'} job`);
      }
      if (engineOfJob(known) !== engineOfJob(request)) {
        throw new HttpError(409, 'id_conflict', `id ${request.id} is already used by a ${engineOfJob(known)} render`);
      }
      return { created: false, status: publicStatus(known) };
    }
    const job = {
      id: request.id,
      kind: request.kind ?? 'render',
      ...(engineOfJob(request) ? { engine: engineOfJob(request) } : {}),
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
    // Reserved in memory first (a concurrent submit of the same id sees it), released when the write fails.
    this.jobs.set(job.id, job);
    try {
      await this.persist(job);
    } catch (error) {
      this.jobs.delete(job.id);
      this.lastPersist.delete(job.id);
      throw error;
    }
    this.pending.push(job);
    this.pump();

    return { created: true, status: publicStatus(job) };
  }

  /**
   * @param {string} id
   * @param {string|null} [kind] when given, a job of another kind answers null (as if unknown)
   */
  async get(id, kind = null) {
    const job = this.jobs.get(id) ?? await this.load(id);
    if (!job || (kind !== null && (job.kind ?? 'render') !== kind)) {
      return null;
    }

    return publicStatus(job);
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
    this.persist(job).catch(() => {});

    const hooks = {
      signal,
      progress: (value) => {
        job.progress = Math.max(job.progress ?? 0, Math.min(1, value));
        if (Date.now() - (this.lastPersist.get(job.id) ?? 0) >= this.persistIntervalMs) {
          this.persist(job).catch(() => {});
        }
      },
      log: (tail) => {
        job.log_tail = tail;
      },
    };

    let changes;
    try {
      const result = await this.run(job.request, hooks);
      changes = { status: 'done', progress: 1, error: null, ...result };
    } catch (error) {
      const code = typeof error?.code === 'string' && /^[a-z][a-z0-9_]*$/.test(error.code) ? error.code : null;
      changes = {
        status: 'failed',
        error: signal.aborted ? INTERRUPTED : String(error?.message ?? error).slice(0, MAX_ERROR_CHARS),
        error_code: signal.aborted ? 'interrupted' : code,
        ...(Array.isArray(error?.tail) ? { log_tail: error.tail } : {}),
      };
    }
    changes.finished_at = this.now().toISOString();
    await this.finalise(job, changes);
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
      await this.finalise(job, { status: 'failed', error: INTERRUPTED, error_code: 'interrupted', finished_at: this.now().toISOString() });
    }
    for (const entry of this.running.values()) {
      entry.controller.abort();
    }
    await Promise.all([...this.running.values()].map((entry) => entry.done));
  }
}

/**
 * Engine of a render job or request (`hyperframes` when absent: requests and statuses from before decision 102);
 * null for assemblies.
 */
export function engineOfJob(job) {
  return (job.kind ?? 'render') === 'render' ? (job.engine ?? 'hyperframes') : null;
}

/**
 * The status answered by `GET /renders/{id}` and `GET /assemblies/{id}` (without the internal request).
 * Jobs persisted before `kind` existed are renders; renders carry their `engine` (`hyperframes` for jobs
 * persisted before it existed). Assemblies also carry the measured result (`frames`,
 * `narration_ms`, `padded_ms`, `trimmed_ms`, `music_gain_db`, `loudness`, `video`; null until done) and
 * `warnings` (empty until done).
 */
export function publicStatus(job) {
  const kind = job.kind ?? 'render';
  const engine = kind === 'render' ? { engine: engineOfJob(job) } : {};
  const assembly = kind === 'assembly'
    ? {
      frames: job.frames ?? null,
      narration_ms: job.narration_ms ?? null,
      padded_ms: job.padded_ms ?? null,
      trimmed_ms: job.trimmed_ms ?? null,
      music_gain_db: job.music_gain_db ?? null,
      loudness: job.loudness ?? null,
      video: job.video ?? null,
      warnings: job.warnings ?? [],
    }
    : {};

  return {
    id: job.id,
    kind,
    ...engine,
    status: job.status,
    progress: job.progress ?? null,
    output: job.output ?? null,
    duration_ms: job.duration_ms ?? null,
    size_bytes: job.size_bytes ?? null,
    ...assembly,
    error: job.error ?? null,
    error_code: job.error_code ?? null,
    log_tail: job.log_tail ?? [],
    created_at: job.created_at ?? null,
    started_at: job.started_at ?? null,
    finished_at: job.finished_at ?? null,
  };
}
