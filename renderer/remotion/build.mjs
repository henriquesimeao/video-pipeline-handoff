/**
 * Bundles the Remotion scene templates (renderer/remotion/src) at image build (decision 102); the service never
 * bundles at runtime.
 *
 *   REMOTION_MODULES_DIR=/opt/renderer-modules node remotion/build.mjs /opt/remotion-bundle
 *   node remotion/build.mjs --print-css        prints the generated src/templates.css (no bundling)
 *
 * First regenerates `src/templates.css` from the HTML templates' <style> blocks (templates-css.mjs; T16d M3), so
 * the bundle always carries the HyperFrames CSS even if the committed copy were stale (the tests keep the copy in
 * step). Then writes the bundle into the given folder (replaced) plus `bundle.json`:
 * `{remotion, bundle_sha256, source_sha256, compositions}` — `bundle_sha256` is `bundleContentHash()` of the
 * written bundle (what `/health` reports as `remotion_bundle`; the service recomputes it from the files on the
 * first `/health`, the manifest value is for people reading the image); `source_sha256` is `sourceHash()` of the
 * files the bundle is built from, which `/health` compares with the mounted sources (`remotion_bundle_stale`).
 */
import { readFile, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BUNDLE_MANIFEST, bundleContentHash, sourceHash } from './bundle-hash.mjs';
import { generateTemplatesCss } from './templates-css.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MODULES_DIR = process.env.REMOTION_MODULES_DIR || '/opt/renderer-modules';
const require = createRequire(path.join(MODULES_DIR, 'package.json'));
const TEMPLATES_CSS = path.join(HERE, 'src', 'templates.css');

export { sourceHash };

/** Writes the generated templates.css when it differs from the file on disk; returns whether it changed. */
async function refreshTemplatesCss() {
  const css = await generateTemplatesCss();
  const current = await readFile(TEMPLATES_CSS, 'utf8').catch(() => null);
  if (current === css) {
    return false;
  }
  await writeFile(TEMPLATES_CSS, css);

  return true;
}

async function main(outDir) {
  if (!outDir || !path.isAbsolute(outDir)) {
    throw new Error('usage: node remotion/build.mjs <absolute output folder> | --print-css');
  }
  if (await refreshTemplatesCss()) {
    process.stderr.write('remotion bundle: src/templates.css regenerated (the committed copy was stale)\n');
  }
  const { bundle } = require('@remotion/bundler');
  const { version } = JSON.parse(await readFile(path.join(MODULES_DIR, 'node_modules', 'remotion', 'package.json'), 'utf8'));
  await rm(outDir, { recursive: true, force: true });

  const started = Date.now();
  await bundle({
    entryPoint: path.join(HERE, 'src', 'index.jsx'),
    outDir,
    enableCaching: false,
    rootDir: HERE,
    // The sources live in /srv/renderer, the packages in REMOTION_MODULES_DIR (not an ancestor of the sources).
    webpackOverride: (config) => ({
      ...config,
      resolve: { ...config.resolve, modules: [path.join(MODULES_DIR, 'node_modules'), 'node_modules'] },
      resolveLoader: { ...config.resolveLoader, modules: [path.join(MODULES_DIR, 'node_modules'), 'node_modules'] },
    }),
    onProgress: (progress) => {
      if (progress % 25 === 0) {
        process.stderr.write(`remotion bundle: ${progress}%\n`);
      }
    },
  });

  const manifest = {
    remotion: version,
    bundle_sha256: await bundleContentHash(outDir),
    source_sha256: await sourceHash(),
    compositions: ['image-motion', 'timeline', 'labeled-diagram', 'narrator-card', 'character-clip'],
  };
  await writeFile(path.join(outDir, BUNDLE_MANIFEST), JSON.stringify(manifest, null, 2) + '\n');
  process.stderr.write(`remotion bundle: ${outDir} in ${((Date.now() - started) / 1000).toFixed(1)} s, bundle ${manifest.bundle_sha256}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const run = process.argv[2] === '--print-css'
    ? generateTemplatesCss().then((css) => process.stdout.write(css))
    : main(process.argv[2]);
  run.catch((error) => {
    process.stderr.write(`remotion bundle failed: ${error?.stack ?? error}\n`);
    process.exit(1);
  });
}
