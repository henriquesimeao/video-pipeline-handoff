/**
 * Dev preview of a generated_animation page (T24b), outside the HTTP service: stages it as Laravel does (index.html
 * with the root data-duration, guard.js, _shared/), checks the shape rules, installs _vendor/ (GSAP + three.js) and
 * writes one still as PNG to stdout (logs to stderr):
 *
 *   docker compose run --rm --no-deps -T renderer node bin/preview-generated.mjs <page> [--at=2] [--duration=4] > still.png
 *
 * <page>: `svg` or `three` (the sample pages in tests/fixtures/generated/), or a path to an .html file readable in
 * the container (e.g. under /srv/renderer or the media volume).
 */
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { snapshotArgs, snapshotFileName } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { loadConfig } from '../lib/config.mjs';
import { checkGeneratedFolder, checkGeneratedPage, describeFindings } from '../lib/generated.mjs';
import { runProcess } from '../lib/process.mjs';
import { samplePage, stageGenerated } from '../tests/support/generated-fixtures.mjs';

const option = (name) => process.argv.find((arg) => arg.startsWith(`--${name}=`))?.slice(name.length + 3);
const page = process.argv.slice(2).find((arg) => !arg.startsWith('--'));
const at = Number(option('at') ?? 2);
const durationS = Number(option('duration') ?? 4);
const log = (line) => process.stderr.write(`${line}\n`);

if (!page || !Number.isFinite(at) || !(durationS > 0)) {
  log('usage: node bin/preview-generated.mjs <svg|three|file.html> [--at=2] [--duration=4] > still.png');
  process.exit(2);
}

const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });
const work = await mkdtemp(path.join(tmpdir(), 'preview-generated-'));

try {
  const html = ['svg', 'three'].includes(page) ? await samplePage(page) : await readFile(page, 'utf8');
  const dir = await stageGenerated(path.join(work, 'scene'), html, { durationS });
  const findings = [...checkGeneratedPage(await readFile(path.join(dir, 'index.html'))), ...await checkGeneratedFolder(dir)];
  if (findings.length > 0) {
    log(`shape rules: ${describeFindings(findings)}`);
    process.exitCode = 1;
  } else {
    await installVendor(dir, config.gsapFile, { threeDir: config.threeDir });
    const output = path.join(work, 'stills');
    const result = await runProcess(config.commands.hyperframes, snapshotArgs({ at: [at] }, { compositionDir: dir, outputDir: output }), { timeoutMs: 120_000 });
    if (result.code !== 0) {
      log(result.tail.join('\n'));
      process.exitCode = 1;
    } else {
      process.stdout.write(await readFile(path.join(output, snapshotFileName(at))));
    }
  }
} finally {
  await rm(work, { recursive: true, force: true });
}
