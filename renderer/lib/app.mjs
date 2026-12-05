import { createHash, timingSafeEqual } from 'node:crypto';
import { parseRenderRequest, parseSnapshotRequest, validId } from './args.mjs';
import { HttpError } from './errors.mjs';

export const MAX_BODY_BYTES = 1024 * 1024;
export const TOKEN_HEADER = 'x-renderer-token';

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
    send(res, error.status, { error: { code: error.code, message: error.message, ...(error.tail ? { log_tail: error.tail } : {}) } });
    return;
  }
  send(res, 500, { error: { code: 'internal_error', message: 'unexpected error in the render service' } });
}

/**
 * Reads a JSON object body of at most {@link MAX_BODY_BYTES}.
 */
export function readJson(req) {
  return new Promise((resolve, reject) => {
    const declared = Number(req.headers['content-length']);
    if (Number.isFinite(declared) && declared > MAX_BODY_BYTES) {
      req.resume();
      reject(new HttpError(413, 'body_too_large', 'request body is larger than 1 MB'));
      return;
    }
    const chunks = [];
    let size = 0;
    let failed = false;
    req.on('data', (chunk) => {
      if (failed) {
        return;
      }
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        failed = true;
        reject(new HttpError(413, 'body_too_large', 'request body is larger than 1 MB'));
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => {
      if (failed) {
        return;
      }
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
    });
    req.on('error', reject);
  });
}

/**
 * Request handler of the render service.
 *
 * - `GET /health` (no token) → `{ok, hyperframes, ffmpeg, chromium}`
 * - `POST /renders` → 202 with the new job's status; 200 with the current status when the id is known
 * - `GET /renders/{id}` → status, 404 when unknown
 * - `POST /snapshots` → 200 `{paths: [...]}` (synchronous)
 *
 * Anything else is 404 (there is no generic FFmpeg endpoint), a known path with another method is 405.
 *
 * @param {{token: string, queue: import('./queue.mjs').RenderQueue, hyperframes: import('./hyperframes.mjs').HyperFrames, defaults: {workers: number}}} deps
 */
export function createHandler({ token, queue, hyperframes, defaults }) {
  const routes = [
    { pattern: /^\/health$/, methods: { GET: health }, open: true },
    { pattern: /^\/renders$/, methods: { POST: submitRender } },
    { pattern: /^\/renders\/([^/]+)$/, methods: { GET: renderStatus } },
    { pattern: /^\/snapshots$/, methods: { POST: snapshot } },
  ];

  async function health(_req, res) {
    const versions = await hyperframes.versions();
    send(res, 200, { ok: Boolean(versions.hyperframes && versions.ffmpeg && versions.chromium), ...versions });
  }

  async function submitRender(req, res) {
    const request = parseRenderRequest(await readJson(req), defaults);
    const { created, status } = await queue.submit(request, (job) => hyperframes.validateRender(job));
    send(res, created ? 202 : 200, status);
  }

  async function renderStatus(_req, res, [rawId]) {
    let id;
    try {
      id = decodeURIComponent(rawId);
    } catch {
      id = '';
    }
    if (!validId(id)) {
      throw new HttpError(404, 'not_found', 'unknown render id');
    }
    const status = await queue.get(id);
    if (!status) {
      throw new HttpError(404, 'not_found', 'unknown render id');
    }
    send(res, 200, status);
  }

  async function snapshot(req, res) {
    const request = parseSnapshotRequest(await readJson(req));
    const controller = new AbortController();
    const onClose = () => {
      if (!res.writableEnded) {
        controller.abort();
      }
    };
    res.on('close', onClose);
    try {
      const paths = await hyperframes.snapshot(request, controller.signal);
      send(res, 200, { paths });
    } finally {
      res.off('close', onClose);
    }
  }

  return async function handle(req, res) {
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
      if (!res.headersSent) {
        sendError(res, error);
      } else {
        res.destroy();
      }
    }
  };
}
