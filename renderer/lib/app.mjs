import { createHash, timingSafeEqual } from 'node:crypto';
import { parseLintRequest, parseRenderRequest, parseSnapshotRequest, validId } from './args.mjs';
import { parseAssemblyRequest } from './assembly.mjs';
import { HttpError } from './errors.mjs';
import { clipFitHash } from './clip.mjs';
import { Slots } from './hyperframes.mjs';
import { parseProbeRequest, publicProbe } from './probe.mjs';

export const MAX_BODY_BYTES = 1024 * 1024;
export const TOKEN_HEADER = 'x-renderer-token';
/** Seconds a client should wait before retrying a snapshot refused because every slot was taken. */
export const SNAPSHOT_RETRY_AFTER_S = 5;
/** Seconds a client should wait before retrying a probe refused because every slot was taken. */
export const PROBE_RETRY_AFTER_S = 1;
/** After a 413, the rest of the body is read and dropped for at most this long / this much, then the connection is cut. */
export const DISCARD_AFTER_413_MS = 2000;
export const DISCARD_AFTER_413_BYTES = 16 * 1024 * 1024;

/**
 * Reads and drops what is left of a refused request body, within {@link DISCARD_AFTER_413_MS} and
 * {@link DISCARD_AFTER_413_BYTES}; past either limit the request is destroyed (`req.destroy()`), which stops a
 * chunked body that never ends. Cutting the connection right away instead would reset it while the client still
 * has the 413 in flight (the kernel answers unread data with a TCP RST), so the client could miss the answer.
 */
function discardRest(req) {
  if (req.readableEnded || req.destroyed) {
    return;
  }
  let discarded = 0;
  const drop = () => {
    clearTimeout(timer);
    req.destroy();
  };
  const timer = setTimeout(drop, DISCARD_AFTER_413_MS);
  req.on('data', (chunk) => {
    discarded += chunk.length;
    if (discarded > DISCARD_AFTER_413_BYTES) {
      drop();
    }
  });
  req.once('end', () => clearTimeout(timer));
  req.once('close', () => clearTimeout(timer));
  req.resume();
}

function digest(value) {
  return createHash('sha256').update(value, 'utf8').digest();
}

/**
 * Constant-time token comparison (hashes first, so lengths never leak through timing).
 */
export function tokenMatches(expected, given) {
  return typeof given === 'string' && given !== '' && timingSafeEqual(digest(expected), digest(given));
}

function send(res, status, body) {
  const json = JSON.stringify(body);
  res.writeHead(status, {
    'content-type': 'application/json; charset=utf-8',
    'content-length': Buffer.byteLength(json),
    'cache-control': 'no-store',
  });
  res.end(json);
}

function sendError(res, error) {
  if (error instanceof HttpError) {
    for (const [name, value] of Object.entries(error.headers ?? {})) {
      res.setHeader(name, value);
    }
    send(res, error.status, { error: { code: error.code, message: error.message, ...(error.tail ? { log_tail: error.tail } : {}) } });
    return;
  }
  send(res, 500, { error: { code: 'internal_error', message: 'unexpected error in the render service' } });
}

function tooLarge() {
  return new HttpError(413, 'body_too_large', 'request body is larger than 1 MB');
}

/**
 * Reads a JSON object body of at most {@link MAX_BODY_BYTES}. Past the limit it stops reading and rejects with 413
 * (the handler answers, then drops the rest of the body within bounds and cuts the connection, also for chunked
 * bodies without a length).
 */
export function readJson(req) {
  return new Promise((resolve, reject) => {
    const declared = Number(req.headers['content-length']);
    if (Number.isFinite(declared) && declared > MAX_BODY_BYTES) {
      reject(tooLarge());
      return;
    }
    const chunks = [];
    let size = 0;
    const onData = (chunk) => {
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        req.off('data', onData);
        req.off('end', onEnd);
        req.pause();
        reject(tooLarge());
        return;
      }
      chunks.push(chunk);
    };
    const onEnd = () => {
      let body;
      try {
        body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
      } catch {
        reject(new HttpError(400, 'invalid_json', 'request body is not valid JSON'));
        return;
      }
      if (body === null || typeof body !== 'object' || Array.isArray(body)) {
        reject(new HttpError(400, 'invalid_json', 'request body must be a JSON object'));
        return;
      }
      resolve(body);
    };
    req.on('data', onData);
    req.on('end', onEnd);
    req.on('error', reject);
  });
}

/**
 * Request handler of the render service.
 *
 * - `GET /health` (no token) → 200 `{ok: true, hyperframes, ffmpeg, chromium, remotion, remotion_bundle,
 *   remotion_bundle_stale, remotion_ok, remotion_problem, clip_fit}`; 503 with `ok: false` when a HyperFrames tool
 *   is missing (Remotion never changes `ok` or the status code). `clip_fit` is the sha256 of lib/clip.mjs and
 *   remotion/src/clip-fit.js (how a character clip is fitted); null when they cannot be read. `dotlottie` is the
 *   version of the dotLottie files in the image (lottie scenes, decision 107); null when they are missing or broken.
 *   `three` is the version of the three.js files in the image (generated_animation pages, T24b); null likewise.
 *   None of them changes `ok`
 * - `POST /renders` → 202 with the new job's status; 200 with the current status when the id is known
 *   (`engine`: `hyperframes` by default, or `remotion`; the same id with the other engine is 409)
 * - `GET /renders/{id}` → status, 404 when unknown
 * - `POST /assemblies` → 202 / 200 like `/renders` (final mix and encode of a long video, see assembler.mjs)
 * - `GET /assemblies/{id}` → status (with `loudness` and `video` when done), 404 when unknown
 *   (renders and assemblies share one id space and one queue; an id of the other kind is 409 on submit, 404 on GET)
 * - `POST /snapshots` → 200 `{paths: [...]}` (synchronous); 503 + `Retry-After` when SNAPSHOT_CONCURRENCY
 *   snapshots already run; the snapshot is cancelled (its processes killed) when the client disconnects
 * - `POST /lint` → 200 `{ok, errors: [{rule, message, line?}], warnings: [...]}` for a generated_animation scene folder
 *   (shape rules + `hyperframes lint` on a staged copy, T24b); synchronous, shares the snapshot slots (503 +
 *   `Retry-After`); cancelled when the client disconnects
 * - `POST /probe` → 200 `{duration_ms, frames, fps, width, height, codec, pix_fmt, has_audio}` of one media file
 *   (synchronous, ffprobe, 20 s); 404 `not_found`, 422 `invalid_media` / `path_escape`, 504 `probe_timeout`;
 *   503 + `Retry-After` when PROBE_CONCURRENCY probes already run; cancelled when the client disconnects
 *
 * Anything else is 404 (there is no generic FFmpeg endpoint), a known path with another method is 405.
 * The returned handler has `abortSnapshots()` (used on shutdown).
 *
 * @param {{token: string, queue: import('./queue.mjs').RenderQueue, hyperframes: import('./hyperframes.mjs').HyperFrames, remotion: import('./remotion.mjs').Remotion, assembler: import('./assembler.mjs').Assembler, defaults: {workers: number}, snapshotConcurrency?: number}} deps
 */
export function createHandler({ token, queue, hyperframes, remotion, assembler, defaults, snapshotConcurrency = 1, probe = null }) {
  const snapshotSlots = new Slots(snapshotConcurrency);
  /** @type {Set<AbortController>} running snapshots and probes (cancelled on shutdown) */
  const activeSnapshots = new Set();

  const routes = [
    { pattern: /^\/health$/, methods: { GET: health }, open: true },
    { pattern: /^\/renders$/, methods: { POST: submitRender } },
    { pattern: /^\/renders\/([^/]+)$/, methods: { GET: (req, res, params) => jobStatus(res, params, 'render', 'unknown render id') } },
    { pattern: /^\/assemblies$/, methods: { POST: submitAssembly } },
    { pattern: /^\/assemblies\/([^/]+)$/, methods: { GET: (req, res, params) => jobStatus(res, params, 'assembly', 'unknown assembly id') } },
    { pattern: /^\/snapshots$/, methods: { POST: snapshot } },
    { pattern: /^\/lint$/, methods: { POST: lint } },
    { pattern: /^\/probe$/, methods: { POST: probeMedia } },
  ];

  /**
   * `ok` (and 200/503) depends only on the HyperFrames tools: a broken Remotion never takes the service down
   * (T16d H1). Remotion is reported apart (`remotion_ok`, `remotion_problem`); its renders get 503
   * `engine_unavailable` at submit.
   */
  async function health(_req, res) {
    const [versions, engine, clipFit, dotlottie, three] = await Promise.all([
      hyperframes.versions(), remotion.health(), clipFitHash(), hyperframes.dotlottieVersion(), hyperframes.threeVersion(),
    ]);
    const ok = Boolean(versions.hyperframes && versions.ffmpeg && versions.chromium);
    const shared = [!versions.chromium && 'chrome-headless-shell not available', !versions.ffmpeg && 'FFmpeg not available'].filter(Boolean);
    const remotionProblem = [engine.problem, ...shared].filter(Boolean).join('; ') || null;
    send(res, ok ? 200 : 503, {
      ok,
      ...versions,
      remotion: engine.remotion,
      remotion_bundle: engine.remotion_bundle,
      remotion_bundle_stale: engine.stale,
      remotion_ok: remotionProblem === null,
      remotion_problem: remotionProblem,
      clip_fit: clipFit,
      dotlottie,
      three,
    });
  }

  async function submitRender(req, res) {
    const request = { ...parseRenderRequest(await readJson(req), defaults), kind: 'render' };
    const validate = request.engine === 'remotion' ? (job) => remotion.validate(job) : (job) => hyperframes.validateRender(job);
    const { created, status } = await queue.submit(request, validate);
    send(res, created ? 202 : 200, status);
  }

  async function submitAssembly(req, res) {
    const request = parseAssemblyRequest(await readJson(req));
    const { created, status } = await queue.submit(request, (job) => assembler.validate(job));
    send(res, created ? 202 : 200, status);
  }

  async function jobStatus(res, [rawId], kind, unknown) {
    let id;
    try {
      id = decodeURIComponent(rawId);
    } catch {
      id = '';
    }
    if (!validId(id)) {
      throw new HttpError(404, 'not_found', unknown);
    }
    const status = await queue.get(id, kind);
    if (!status) {
      throw new HttpError(404, 'not_found', unknown);
    }
    send(res, 200, status);
  }

  async function snapshot(req, res) {
    const request = parseSnapshotRequest(await readJson(req));
    const paths = await withSnapshotSlot(res, (signal) => hyperframes.snapshot(request, signal));
    send(res, 200, { paths });
  }

  /**
   * `POST /lint {composition_dir}` (T24b): shape rules of a generated page plus `hyperframes lint`, on a staged copy.
   * Uses a snapshot slot (each is a CPU-bound child process).
   */
  async function lint(req, res) {
    const request = parseLintRequest(await readJson(req));
    send(res, 200, await withSnapshotSlot(res, (signal) => hyperframes.lint(request, signal)));
  }

  /**
   * Runs `work` in a snapshot slot (503 + Retry-After when all SNAPSHOT_CONCURRENCY are taken); its signal aborts
   * when the client disconnects or the service shuts down.
   */
  async function withSnapshotSlot(res, work) {
    const release = snapshotSlots.tryAcquire();
    if (!release) {
      throw Object.assign(
        new HttpError(503, 'busy', `${snapshotSlots.capacity} snapshot(s) already running; retry later`),
        { headers: { 'retry-after': String(SNAPSHOT_RETRY_AFTER_S) } },
      );
    }
    const controller = new AbortController();
    activeSnapshots.add(controller);
    const onClose = () => {
      if (!res.writableEnded) {
        controller.abort();
      }
    };
    res.on('close', onClose);
    try {
      return await work(controller.signal);
    } finally {
      res.off('close', onClose);
      activeSnapshots.delete(controller);
      release();
    }
  }

  /**
   * `POST /probe {path}` (T18b §1): ffprobe facts of one media file. The file is reached without symlinks; at most
   * PROBE_CONCURRENCY probes run at once (the prober's slots, shared with the submit-time checks of a character
   * clip; 503 + Retry-After above); closing the connection kills the ffprobe.
   *
   * Accepted race (T18g L6): the file is checked for symlinks first and opened by ffprobe afterwards, so a writer
   * that can swap it in between could make the probe read another file inside the container. The endpoint needs
   * the token and only returns metadata (duration, size, codec), so this stays as it is.
   */
  async function probeMedia(req, res) {
    if (!probe) {
      throw new HttpError(404, 'not_found', 'no such endpoint');
    }
    const request = parseProbeRequest(await readJson(req));
    const file = await probe.paths.fileWithoutSymlinks(request.path, 'path');
    const controller = new AbortController();
    activeSnapshots.add(controller);
    const onClose = () => {
      if (!res.writableEnded) {
        controller.abort();
      }
    };
    res.on('close', onClose);
    try {
      send(res, 200, publicProbe(await probe.prober.probe(file, { signal: controller.signal, limited: true })));
    } finally {
      res.off('close', onClose);
      activeSnapshots.delete(controller);
    }
  }

  async function handle(req, res) {
    try {
      const { pathname } = new URL(req.url ?? '/', 'http://renderer');
      const route = routes.find((candidate) => candidate.pattern.test(pathname));
      if (!route) {
        throw new HttpError(404, 'not_found', 'no such endpoint');
      }
      if (!route.open && !tokenMatches(token, req.headers[TOKEN_HEADER])) {
        req.resume();
        throw new HttpError(401, 'unauthorized', 'missing or wrong X-Renderer-Token');
      }
      const action = route.methods[req.method ?? 'GET'];
      if (!action) {
        req.resume();
        res.setHeader('allow', Object.keys(route.methods).join(', '));
        throw new HttpError(405, 'method_not_allowed', 'method not allowed');
      }
      await action(req, res, route.pattern.exec(pathname).slice(1));
    } catch (error) {
      if (!(error instanceof HttpError)) {
        console.error('[renderer] request failed:', error?.stack ?? error);
      }
      if (error instanceof HttpError && error.status === 413) {
        // The body is not read past the limit: answer first, then drop the rest within bounds (see discardRest).
        res.once('finish', () => discardRest(req));
      }
      if (!res.headersSent && !res.destroyed) {
        sendError(res, error);
      } else {
        res.destroy();
      }
    }
  }

  handle.abortSnapshots = () => {
    for (const controller of activeSnapshots) {
      controller.abort();
    }
  };

  return handle;
}
