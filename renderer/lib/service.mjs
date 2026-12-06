import { createServer } from 'node:http';
import { PROBE_RETRY_AFTER_S, createHandler } from './app.mjs';
import { Assembler } from './assembler.mjs';
import { ClipFitter } from './clip.mjs';
import { HyperFrames, Slots } from './hyperframes.mjs';
import { MediaPaths, SERVICE_DIR, STAGING_DIR } from './paths.mjs';
import { MediaProber, PROBE_TIMEOUT_MS } from './probe.mjs';
import { RenderQueue } from './queue.mjs';
import { Remotion } from './remotion.mjs';

/**
 * Wires paths, queue, HyperFrames runner and HTTP handler. Recovers persisted jobs (and cleans the staging and
 * work folders) before accepting requests.
 *
 * @param {ReturnType<typeof import('./config.mjs').loadConfig>} config
 */
export async function createService(config) {
  const paths = await MediaPaths.create(config.mediaRoot);

  // One prober for `POST /probe` and the character clip fitting, so both see the same numbers (T18b). Its slots
  // (PROBE_CONCURRENCY) also limit the submit-time checks of a character clip (T18g L5).
  const probeSlots = new Slots(config.probeConcurrency ?? 2);
  const prober = new MediaProber({
    ffprobe: config.commands.ffprobe,
    timeoutMs: config.probeTimeoutMs ?? PROBE_TIMEOUT_MS,
    slots: probeSlots,
    retryAfterS: PROBE_RETRY_AFTER_S,
  });
  const clips = new ClipFitter({ ffmpeg: config.commands.ffmpeg, prober });
  const hyperframes = new HyperFrames({ paths, config, clips });
  const assertFreeSpace = (extraBytes = 0) => hyperframes.assertFreeSpace(extraBytes);
  const assembler = new Assembler({ paths, config, assertFreeSpace });
  const remotion = new Remotion({ paths, config, assertFreeSpace, clips });
  const queue = new RenderQueue({
    serviceDir: paths.reservedPath(SERVICE_DIR),
    stagingDir: paths.reservedPath(STAGING_DIR),
    concurrency: config.concurrency,
    run: (request, hooks) => {
      if (request.kind === 'assembly') {
        return assembler.assemble(request, hooks);
      }
      return request.engine === 'remotion' ? remotion.render(request, hooks) : hyperframes.render(request, hooks);
    },
  });
  const interrupted = await queue.recover();

  const handler = createHandler({
    token: config.token,
    queue,
    hyperframes,
    remotion,
    assembler,
    defaults: { workers: config.workers },
    snapshotConcurrency: config.snapshotConcurrency ?? 1,
    probe: { paths, prober },
  });
  const server = createServer(handler);
  // Time to receive a whole request (headers and body); answers may take longer (snapshots are synchronous).
  server.requestTimeout = config.requestTimeoutMs ?? 60_000;
  server.headersTimeout = Math.min(30_000, server.requestTimeout);

  return {
    server,
    queue,
    hyperframes,
    remotion,
    assembler,
    interrupted,
    /**
     * Stops accepting connections first, then cancels snapshots and drains the queue (running renders are
     * killed and marked interrompido), then closes the remaining connections.
     */
    async close() {
      const closed = new Promise((resolve) => server.close(() => resolve()));
      server.closeIdleConnections();
      handler.abortSnapshots();
      await queue.shutdown();
      server.closeAllConnections();
      await closed;
    },
  };
}
