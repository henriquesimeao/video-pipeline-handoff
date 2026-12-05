/**
 * Renders a fixture straight with the HyperFrames CLI, outside the HTTP service and outside the media volume:
 *
 *   docker compose run --rm --no-deps renderer node bin/render-fixture.mjs [fixture=smoke] [--quality=draft]
 *
 * The fixture (read-only bind mount) is copied to a new temporary folder with the image's GSAP as
 * `_vendor/gsap.min.js` (what the service does), rendered with the service's own argument builder, probed
 * with ffprobe, and the temporary folder is removed at the end.
 */
import { cp, mkdtemp, rm, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { QUALITIES, renderArgs } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { loadConfig } from '../lib/config.mjs';
import { runProcess } from '../lib/process.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const positional = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
const quality = process.argv.find((arg) => arg.startsWith('--quality='))?.slice('--quality='.length) ?? 'draft';
const workersOption = process.argv.find((arg) => arg.startsWith('--workers='))?.slice('--workers='.length);
const fixture = positional[0] ?? 'smoke';

if (!/^[a-z0-9_-]+$/.test(fixture) || !QUALITIES.includes(quality) || (workersOption !== undefined && !/^([1-9]|1[0-9]|2[0-4])$/.test(workersOption))) {
  console.error('usage: node bin/render-fixture.mjs [fixture] [--quality=draft|looks|delivery|standard|high] [--workers=1..24]');
  process.exit(2);
}

// Only the commands and GSAP path matter here; the token is not used.
const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });
const work = await mkdtemp(path.join(tmpdir(), 'render-fixture-'));

try {
  const compositionDir = path.join(work, fixture);
  await cp(path.join(root, 'fixtures', fixture), compositionDir, { recursive: true });
  await installVendor(compositionDir, config.gsapFile);
  const output = path.join(work, `${fixture}.mp4`);

  const args = renderArgs(
    { composition: 'index.html', fps: 30, workers: workersOption ? Number(workersOption) : config.workers, quality, videoBitrate: '8M' },
    { compositionDir, output, variablesFile: null },
  );
  console.log(`$ hyperframes ${args.join(' ')}`);
  const started = Date.now();
  const result = await runProcess(config.commands.hyperframes, args, {
    timeoutMs: 600_000,
    env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' },
    onLine: (line) => console.log(`  ${line}`),
  });
  const seconds = ((Date.now() - started) / 1000).toFixed(1);
  if (result.code !== 0) {
    console.error(`render failed after ${seconds} s (exit ${result.code ?? result.signal})`);
    process.exitCode = 1;
  } else {
    const { size } = await stat(output);
    console.log(`render time: ${seconds} s, size: ${size} bytes`);
    const probe = await runProcess(config.commands.ffprobe, [
      '-v', 'error', '-select_streams', 'v:0',
      '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,avg_frame_rate,pix_fmt,nb_frames:format=duration,bit_rate',
      '-of', 'default=noprint_wrappers=1', output,
    ], { timeoutMs: 30_000 });
    console.log('ffprobe:');
    console.log(probe.stdout.trimEnd());
  }
} finally {
  await rm(work, { recursive: true, force: true });
}
