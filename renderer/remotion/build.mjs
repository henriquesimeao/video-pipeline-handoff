/**
 * Bundles the Remotion scene templates (renderer/remotion/src) at image build (decision 102); the service never
 * bundles at runtime.
 *
 *   REMOTION_MODULES_DIR=/opt/renderer-modules node remotion/build.mjs /opt/remotion-bundle
 *
 * Writes the bundle into the given folder (replaced) plus `bundle.json`:
 * `{remotion, bundle_sha256, source_sha256, compositions}` — `bundle_sha256` is `bundleContentHash()` of the
 * written bundle (what `/health` reports as `remotion_bundle`; the service recomputes it from the files at
 * runtime, the manifest value is for people reading the image); `source_sha256` covers the files the bundle is
 * built from (remotion/src/** and templates/hyperframes/_shared/scene.css), for information only.
 */
import { createHash } from 'node:crypto';
import { readdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BUNDLE_MANIFEST, bundleContentHash } from './bundle-hash.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const RENDERER_ROOT = path.dirname(HERE);
const MODULES_DIR = process.env.REMOTION_MODULES_DIR || '/opt/renderer-modules';
const require = createRequire(path.join(MODULES_DIR, 'package.json'));
const SOURCES = [path.join(HERE, 'src'), path.join(RENDERER_ROOT, 'templates', 'hyperframes', '_shared', 'scene.css')];

async function files(entry) {
  const info = await readdir(entry, { withFileTypes: true }).catch((error) => (error.code === 'ENOTDIR' ? null : Promise.reject(error)));
  if (info === null) {
    return [entry];
  }
  const nested = await Promise.all(info.filter((item) => !item.name.startsWith('.')).map((item) => files(path.join(entry, item.name))));

  return nested.flat();
}

/** SHA-256 of the bundle's sources: relative path and content of each file, in sorted order. */
export async function sourceHash() {
  const all = (await Promise.all(SOURCES.map(files))).flat().sort();
  const hash = createHash('sha256');
  for (const file of all) {
    hash.update(path.relative(RENDERER_ROOT, file).split(path.sep).join('/'));
    hash.update('\0');
    hash.update(await readFile(file));
    hash.update('\0');
  }

  return hash.digest('hex');
}

async function main(outDir) {
  if (!outDir || !path.isAbsolute(outDir)) {
    throw new Error('usage: node remotion/build.mjs <absolute output folder>');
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
    compositions: ['image-motion', 'timeline', 'labeled-diagram', 'narrator-card'],
  };
  await writeFile(path.join(outDir, BUNDLE_MANIFEST), JSON.stringify(manifest, null, 2) + '\n');
  process.stderr.write(`remotion bundle: ${outDir} in ${((Date.now() - started) / 1000).toFixed(1)} s, bundle ${manifest.bundle_sha256}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) {
  main(process.argv[2]).catch((error) => {
    process.stderr.write(`remotion bundle failed: ${error?.stack ?? error}\n`);
    process.exit(1);
  });
}
