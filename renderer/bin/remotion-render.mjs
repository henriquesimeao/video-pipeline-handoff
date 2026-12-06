/**
 * Remotion child of the render service (decision 102), started by lib/remotion.mjs with an argument array:
 *
 *   node bin/remotion-render.mjs --version          prints the @remotion/renderer version
 *   node bin/remotion-render.mjs render --job=<f>   renders the job file written by the service
 *
 * The job file (`remotionJob()` in lib/args.mjs) names the bundle built at image build (`serve_url`), the
 * composition, the scene folder, the output and the variables. This process:
 *
 * 1. serves `<composition_dir>/media/` on 127.0.0.1 (random port, random path prefix, GET/HEAD only, nothing
 *    outside that folder, no symlinks: the service already refused folders that contain one);
 * 2. opens the image's chrome-headless-shell (`browser_executable`; never downloads a browser) and renders with
 *    `renderMedia()`: H.264, yuv420p, BT.709, no audio track, exactly `frames` frames, `video_bitrate`;
 * 3. prints `@remotion-progress {"progress":…}` lines (stdout) and exits 0, or prints the error (stderr) and
 *    exits 1. SIGTERM/SIGINT cancel the render and close the browser before exiting. Right after the browser
 *    starts it prints `@remotion-browser {"pid":…}`: Remotion launches Chrome `detached` (its own process group),
 *    so the service kills that group itself after this process ends (lib/remotion.mjs). The service runs this
 *    process with TMPDIR = the job's work folder, so Chrome's profile and Remotion's temporary files live there.
 *
 * Nothing goes to the network: the bundle is local, media come from 127.0.0.1, fonts are the image's, and the
 * Remotion licence usage event is not sent (no `licenseKey`; free licence, decision 70).
 */
import { createReadStream } from 'node:fs';
import { lstat, readFile, realpath, stat } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import path from 'node:path';
import { remotionFfmpegArgs } from '../lib/args.mjs';
import { detachedChildren } from '../lib/procfs.mjs';

/** Line printed (stdout) with the pid of the browser `openBrowser()` started; lib/remotion.mjs reads it. */
export const BROWSER_MARKER = '@remotion-browser ';

const MODULES_DIR = process.env.REMOTION_MODULES_DIR || '/opt/renderer-modules';
const require = createRequire(path.join(MODULES_DIR, 'package.json'));

const CONTENT_TYPES = {
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.png': 'image/png',
  '.webp': 'image/webp',
  '.gif': 'image/gif',
  '.svg': 'image/svg+xml',
  // The fitted character clip (lib/clip.mjs), read by <OffthreadVideo> through Remotion's compositor.
  '.mp4': 'video/mp4',
};

function option(args, name) {
  const found = args.find((arg) => arg.startsWith(`${name}=`));

  return found === undefined ? undefined : found.slice(name.length + 1);
}

function isInside(root, candidate) {
  return candidate === root || candidate.startsWith(root + path.sep);
}

/**
 * Real path of `<compositionDir>/media`, or null when the scene has no `media/` folder (every request is then a
 * 404 and a template that needs a file fails the render). Refused (throws): `media` as a symlink or anything other
 * than a folder, and a `media` whose real path is not inside the real `compositionDir`. The service already
 * refused folders that contain a symlink; this is the child's own check (T16d L2).
 */
export async function mediaFolder(compositionDir) {
  const root = await realpath(compositionDir);
  const candidate = path.join(compositionDir, 'media');
  const info = await lstat(candidate).catch((error) => (error.code === 'ENOENT' ? null : Promise.reject(error)));
  if (info === null) {
    return null;
  }
  if (info.isSymbolicLink()) {
    throw new Error('composition_dir/media must not be a symlink');
  }
  if (!info.isDirectory()) {
    throw new Error('composition_dir/media must be a folder');
  }
  const real = await realpath(candidate);
  if (!isInside(root, real)) {
    throw new Error('composition_dir/media must be inside composition_dir');
  }

  return real;
}

/**
 * Static server for one scene's `media/` folder ({@link mediaFolder}). URLs are `<base>/media/<relative path>`;
 * anything else, a `..` segment, a dot file, a path that resolves outside the folder or a non-file is 404.
 *
 * @returns {Promise<{base: string, close: () => Promise<void>}>}
 */
export async function serveMedia(compositionDir) {
  const mediaRoot = await mediaFolder(compositionDir);
  const prefix = `/${randomUUID()}/media/`;
  const server = createServer(async (req, res) => {
    const notFound = () => {
      res.writeHead(404, { 'content-type': 'text/plain' });
      res.end('not found');
    };
    try {
      if ((req.method !== 'GET' && req.method !== 'HEAD') || !mediaRoot) {
        return notFound();
      }
      const { pathname } = new URL(req.url ?? '/', 'http://127.0.0.1');
      if (!pathname.startsWith(prefix)) {
        return notFound();
      }
      const segments = pathname.slice(prefix.length).split('/').map((segment) => decodeURIComponent(segment));
      if (segments.length === 0 || segments.some((segment) => segment === '' || segment.startsWith('.') || segment.includes('\0') || segment.includes('\\'))) {
        return notFound();
      }
      const file = await realpath(path.join(mediaRoot, ...segments)).catch(() => null);
      if (!file || !isInside(mediaRoot, file)) {
        return notFound();
      }
      const info = await stat(file);
      if (!info.isFile()) {
        return notFound();
      }
      res.writeHead(200, {
        'content-type': CONTENT_TYPES[path.extname(file).toLowerCase()] ?? 'application/octet-stream',
        'content-length': info.size,
        'access-control-allow-origin': '*',
        'cache-control': 'no-store',
      });
      if (req.method === 'HEAD') {
        return res.end();
      }
      createReadStream(file).on('error', () => res.destroy()).pipe(res);
    } catch {
      if (!res.headersSent) {
        notFound();
      } else {
        res.destroy();
      }
    }
  });
  await new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', resolve);
  });
  const { port } = server.address();

  return {
    base: `http://127.0.0.1:${port}${prefix.slice(0, -'media/'.length - 1)}`,
    close: () => new Promise((resolve) => {
      server.closeAllConnections();
      server.close(() => resolve());
    }),
  };
}

async function render(jobFile) {
  const job = JSON.parse(await readFile(jobFile, 'utf8'));
  if (!job.browser_executable) {
    throw new Error('no browser: PRODUCER_HEADLESS_SHELL_PATH is not set (the image entrypoint sets it); refusing to download one');
  }
  const { openBrowser, renderMedia, selectComposition, makeCancelSignal } = require('@remotion/renderer');
  const { cancelSignal, cancel } = makeCancelSignal();
  let browser = null;
  let stopping = false;
  const stop = () => {
    if (stopping) {
      return;
    }
    stopping = true;
    process.stderr.write('remotion render: cancelled\n');
    cancel();
    browser?.close({ silent: true }).catch(() => {});
  };
  process.on('SIGTERM', stop);
  process.on('SIGINT', stop);

  const media = await serveMedia(job.composition_dir);
  const refuseDownload = () => {
    throw new Error('refusing to download a browser (the render must work offline)');
  };
  const common = {
    browserExecutable: job.browser_executable,
    chromeMode: 'headless-shell',
    // Software GL, like HyperFrames' --no-browser-gpu: no GPU probe in the container, same pixels on every run.
    chromiumOptions: { gl: 'swangle' },
    logLevel: 'warn',
    onBrowserDownload: refuseDownload,
    timeoutInMilliseconds: 60_000,
  };
  const inputProps = { frames: job.frames, fps: job.fps, mediaBaseUrl: media.base, variables: job.variables ?? {} };

  try {
    browser = await openBrowser('chrome', {
      browserExecutable: common.browserExecutable,
      chromeMode: common.chromeMode,
      chromiumOptions: common.chromiumOptions,
      logLevel: common.logLevel,
    });
    // Remotion starts Chrome in its own process group (`detached: true` in BrowserRunner.js), out of reach of
    // the service's group kill: tell the service its pid, so it can kill it whatever happens to this process.
    for (const pid of await detachedChildren()) {
      process.stdout.write(`${BROWSER_MARKER}${JSON.stringify({ pid })}\n`);
    }
    if (stopping) {
      throw new Error('cancelled');
    }
    const composition = await selectComposition({
      ...common,
      serveUrl: job.serve_url,
      id: job.composition,
      inputProps,
      puppeteerInstance: browser,
    });
    if (composition.durationInFrames !== job.frames || composition.fps !== job.fps || composition.width !== 1920 || composition.height !== 1080) {
      throw new Error(`composition ${job.composition} resolved to ${composition.width}x${composition.height}, `
        + `${composition.durationInFrames} frames at ${composition.fps} fps; expected 1920x1080, ${job.frames} frames at ${job.fps} fps`);
    }

    let last = -1;
    await renderMedia({
      ...common,
      serveUrl: job.serve_url,
      composition,
      inputProps,
      puppeteerInstance: browser,
      codec: 'h264',
      outputLocation: job.output,
      overwrite: true,
      muted: true,
      enforceAudioTrack: false,
      pixelFormat: 'yuv420p',
      colorSpace: 'bt709',
      imageFormat: 'jpeg',
      jpegQuality: job.jpeg_quality,
      x264Preset: job.x264_preset,
      videoBitrate: job.video_bitrate,
      concurrency: job.concurrency,
      cancelSignal,
      ffmpegOverride: ({ args }) => remotionFfmpegArgs(args),
      onProgress: ({ progress }) => {
        const rounded = Math.floor(progress * 100);
        if (rounded > last) {
          last = rounded;
          process.stdout.write(`@remotion-progress ${JSON.stringify({ progress: Number(progress.toFixed(4)) })}\n`);
        }
      },
    });
  } finally {
    await browser?.close({ silent: true }).catch(() => {});
    await media.close();
  }
}

async function main(args) {
  if (args[0] === '--version') {
    const pkg = JSON.parse(await readFile(path.join(MODULES_DIR, 'node_modules', '@remotion', 'renderer', 'package.json'), 'utf8'));
    process.stdout.write(`${pkg.version}\n`);
    return 0;
  }
  if (args[0] === 'render' && option(args, '--job')) {
    await render(option(args, '--job'));
    return 0;
  }
  process.stderr.write('usage: remotion-render.mjs --version | render --job=<file>\n');

  return 2;
}

if (import.meta.url === `file://${process.argv[1]}`) {
  main(process.argv.slice(2)).then(
    (code) => process.exit(code),
    (error) => {
      process.stderr.write(`remotion render: ${String(error?.message ?? error).split('\n')[0]}\n`);
      process.exit(1);
    },
  );
}
