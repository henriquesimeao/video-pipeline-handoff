import { mkdir } from 'node:fs/promises';
import { createServer } from 'node:http';
import path from 'node:path';
import { createHandler } from './app.mjs';
import { HyperFrames } from './hyperframes.mjs';
import { MediaPaths } from './paths.mjs';
import { RenderQueue } from './queue.mjs';

/**
 * Wires paths, queue, HyperFrames runner and HTTP handler. Recovers persisted jobs before accepting requests.
 *
 * @param {ReturnType<typeof import('./config.mjs').loadConfig>} config
 */
export async function createService(config) {
  const paths = await MediaPaths.create(config.mediaRoot);
  const rendersDir = path.join(paths.root, 'renders');
  await mkdir(rendersDir, { recursive: true });

  const hyperframes = new HyperFrames({ paths, rendersDir, config });
  const queue = new RenderQueue({
    rendersDir,
    concurrency: config.concurrency,
    run: (request, hooks) => hyperframes.render(request, hooks),
  });
  const interrupted = await queue.recover();

  const server = createServer(createHandler({
    token: config.token,
    queue,
    hyperframes,
    defaults: { workers: config.workers },
  }));
  server.requestTimeout = 0;
  server.headersTimeout = 30_000;

  return {
    server,
    queue,
    hyperframes,
    interrupted,
    async close() {
      await queue.shutdown();
      await new Promise((resolve) => server.close(() => resolve()));
    },
  };
}
