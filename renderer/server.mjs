/**
 * Render service (decisions 16, 70, 79): internal HTTP API in front of the HyperFrames CLI.
 * Node built-ins only. See lib/app.mjs for the endpoints and lib/config.mjs for the environment.
 */
import { loadConfig } from './lib/config.mjs';
import { createService } from './lib/service.mjs';

let config;
try {
  config = loadConfig();
} catch (error) {
  console.error(`[renderer] configuration error: ${error.message}`);
  process.exit(1);
}

const service = await createService(config);
if (service.interrupted > 0) {
  console.log(`[renderer] ${service.interrupted} job(s) interrupted by the last restart marked as failed`);
}

service.server.listen(config.port, '0.0.0.0', () => {
  console.log(`[renderer] listening on :${config.port} (concurrency ${config.concurrency}, workers ${config.workers}, `
    + `snapshots ${config.snapshotConcurrency}, min free ${config.minFreeGb} GB)`);
});

let stopping = false;
for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, async () => {
    if (stopping) {
      return;
    }
    stopping = true;
    console.log(`[renderer] ${signal}: closing the server, then stopping running renders`);
    await service.close();
    process.exit(0);
  });
}
