/**
 * T21 animation spike runner (not part of the service).
 *
 *   docker compose run --rm --no-deps renderer node spikes/animation/run.mjs <composition> [variant] [--tag=<name>]
 *   docker compose run --rm --no-deps renderer node spikes/animation/run.mjs <composition> [variant] --snapshot=0,5.5,9
 *   docker compose run --rm --no-deps renderer node spikes/animation/run.mjs compare <name-a> <name-b>
 *
 * Compositions: elevator_3d (variants full, lite) and lottie_explainer (variant default).
 *
 * A render: checks the composition's lib/ files against libs.lock.json, stages the composition the way the service
 * stages a scene (the folder + `_shared/` from the templates + the image's GSAP as `_vendor/gsap.min.js`), runs
 * `hyperframes lint`, renders with the service's own argument builder (`renderArgs` of lib/args.mjs, with the values
 * Laravel sends for scenes: fps 30, quality high, video_bitrate 20M, RENDER_WORKERS workers, software GL) and the
 * service's environment (HYPERFRAMES_RENDER_LOCK=off, extract cache in the work folder), while sampling the memory of
 * every process below this one in /proc. Then it probes the MP4, writes its per-frame `framemd5` and prints one JSON
 * line with the measurements (also saved as <name>.json).
 *
 * Output folder: SPIKE_OUT (default /var/www/html/storage/app/spikes/animation, on the media volume: the renderer
 * container cannot write to the checkout). Copy it to the repository root (gitignored `spikes/`) with
 *   docker compose run --rm --no-deps app cp -R storage/app/spikes/animation/. spikes/animation/
 *
 * `compare` reads two <name>.framemd5 files and reports whether every decoded frame is identical, and the first
 * frame that differs.
 */
import { createHash } from 'node:crypto';
import { cp, mkdir, mkdtemp, readFile, readdir, rename, rm, stat, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { renderArgs, snapshotArgs } from '../../lib/args.mjs';
import { installVendor } from '../../lib/composition.mjs';
import { loadConfig } from '../../lib/config.mjs';
import { listPids, readStat } from '../../lib/procfs.mjs';
import { runProcess } from '../../lib/process.mjs';
import { SHARED_DIR, TEMPLATES_ROOT } from '../../lib/templates.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const OUT = process.env.SPIKE_OUT || '/var/www/html/storage/app/spikes/animation';
const COMPOSITIONS = {
  elevator_3d: ['full', 'lite'],
  lottie_explainer: ['default'],
};
/** What Laravel sends for a scene render (config/pipeline.php render.scene_quality / scene_video_bitrate). */
const SCENE_REQUEST = { composition: 'index.html', fps: 30, quality: 'high', videoBitrate: '20M' };
const SAMPLE_MS = 200;

const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });

function usage(message) {
  if (message) {
    console.error(message);
  }
  console.error('usage: node spikes/animation/run.mjs <elevator_3d|lottie_explainer> [variant] [--tag=<name>] [--snapshot=<s,…>] [--timeout-s=<n>]');
  console.error('       node spikes/animation/run.mjs compare <name-a> <name-b>');
  process.exit(2);
}

function option(name) {
  return process.argv.find((arg) => arg.startsWith(`--${name}=`))?.slice(name.length + 3);
}

const sha256 = async (file) => createHash('sha256').update(await readFile(file)).digest('hex');

/** The composition's lib/ files must match libs.lock.json (fetch-libs.sh copies them; a wrong copy never renders). */
async function verifyLibs(composition) {
  const lock = JSON.parse(await readFile(path.join(HERE, 'libs.lock.json'), 'utf8'));
  const checked = [];
  for (const pkg of lock.packages) {
    for (const file of pkg.files.filter((entry) => entry.dest.startsWith(`${composition}/`))) {
      const actual = await sha256(path.join(HERE, file.dest)).catch(() => null);
      if (actual !== file.sha256) {
        throw new Error(`${file.dest}: ${actual === null ? 'missing' : 'sha256 mismatch'}; run spikes/animation/fetch-libs.sh`);
      }
      checked.push(`${pkg.name}@${pkg.version}:${file.src}`);
    }
  }

  return checked;
}

/** Staged scene folder: the composition + `_shared/` + `_vendor/gsap.min.js`, in a new temporary folder. */
async function stage(composition, variant) {
  const work = await mkdtemp(path.join(tmpdir(), 'spike-animation-'));
  const dir = path.join(work, composition);
  await cp(path.join(HERE, composition), dir, { recursive: true });
  await cp(path.join(TEMPLATES_ROOT, SHARED_DIR), path.join(dir, SHARED_DIR), { recursive: true });
  await installVendor(dir, config.gsapFile);
  const variablesFile = composition === 'elevator_3d' ? path.join(work, 'variables.json') : null;
  if (variablesFile) {
    await writeFile(variablesFile, JSON.stringify({ variant }));
  }

  return { work, dir, variablesFile };
}

async function lint(dir) {
  const result = await runProcess(config.commands.hyperframes, ['lint', '--json', dir], { timeoutMs: 120_000 });
  try {
    const findings = JSON.parse(result.stdout);

    return {
      errors: findings.errorCount ?? 0,
      warnings: findings.warningCount ?? 0,
      findings: (findings.findings ?? []).map((finding) => `${finding.severity} ${finding.code}: ${finding.message}`),
    };
  } catch {
    return { errors: 1, warnings: 0, findings: [`lint output is not JSON (exit ${result.code}): ${result.tail.join(' | ')}`] };
  }
}

/** kB value of one line of /proc/<pid>/status or smaps_rollup (`VmRSS:  1234 kB`). */
async function procKb(file, field) {
  try {
    const match = (await readFile(file, 'utf8')).match(new RegExp(`^${field}:\\s+(\\d+) kB`, 'm'));

    return match ? Number(match[1]) : 0;
  } catch {
    return 0;
  }
}

/**
 * Memory of every process below this one (the hyperframes CLI, Chrome and its helpers, FFmpeg), sampled every
 * SAMPLE_MS. RSS summed over processes counts shared pages once per process (an upper bound); PSS splits them.
 * The container's cgroup `memory.peak` is read at the end as a cross-check (it includes this runner and page cache).
 */
function memorySampler() {
  const peak = { rssKb: 0, pssKb: 0, processes: 0, samples: 0 };
  let busy = false;
  const sample = async () => {
    if (busy) {
      return;
    }
    busy = true;
    try {
      const stats = (await Promise.all((await listPids()).map((pid) => readStat(pid)))).filter(Boolean);
      const children = new Map();
      for (const stat of stats) {
        children.set(stat.ppid, [...(children.get(stat.ppid) ?? []), stat.pid]);
      }
      const tree = [];
      const pending = [...(children.get(process.pid) ?? [])];
      while (pending.length > 0) {
        const pid = pending.pop();
        tree.push(pid);
        pending.push(...(children.get(pid) ?? []));
      }
      let rss = 0;
      let pss = 0;
      for (const pid of tree) {
        rss += await procKb(`/proc/${pid}/status`, 'VmRSS');
        pss += await procKb(`/proc/${pid}/smaps_rollup`, 'Pss');
      }
      peak.rssKb = Math.max(peak.rssKb, rss);
      peak.pssKb = Math.max(peak.pssKb, pss);
      peak.processes = Math.max(peak.processes, tree.length);
      peak.samples += 1;
    } finally {
      busy = false;
    }
  };
  const timer = setInterval(sample, SAMPLE_MS);

  return {
    async stop() {
      clearInterval(timer);
      const cgroupPeak = await readFile('/sys/fs/cgroup/memory.peak', 'utf8').then((text) => Number(text.trim()), () => null);

      return {
        peak_tree_rss_mb: Math.round(peak.rssKb / 1024),
        peak_tree_pss_mb: Math.round(peak.pssKb / 1024),
        peak_processes: peak.processes,
        memory_samples: peak.samples,
        cgroup_memory_peak_mb: cgroupPeak === null ? null : Math.round(cgroupPeak / 1024 / 1024),
      };
    },
  };
}

async function probe(file) {
  const result = await runProcess(config.commands.ffprobe, [
    '-v', 'error', '-select_streams', 'v:0', '-count_packets',
    '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,pix_fmt,nb_read_packets:format=duration',
    '-of', 'json', file,
  ], { timeoutMs: 60_000 });
  const json = JSON.parse(result.stdout);
  const video = json.streams?.[0] ?? {};

  return {
    codec: video.codec_name, profile: video.profile, width: video.width, height: video.height, fps: video.r_frame_rate,
    pix_fmt: video.pix_fmt, frames: Number(video.nb_read_packets), duration_s: Number(json.format?.duration),
  };
}

async function frameMd5(file, target) {
  const result = await runProcess(config.commands.ffmpeg, ['-v', 'error', '-nostdin', '-i', file, '-map', '0:v:0', '-f', 'framemd5', '-y', target], { timeoutMs: 120_000 });
  if (result.code !== 0) {
    throw new Error(`framemd5 failed: ${result.tail.join(' | ')}`);
  }
}

/** Browser lines the CLI forwards (`[Browser]`, `[Browser:ERROR]`, `[Browser:WARN]`, `[Browser:PAGEERROR]`, `[non-blocking]`). */
function classify(lines) {
  const browser = lines.filter((line) => /\[(Browser(:[A-Z]+)?|non-blocking|HyperFrames)\]/.test(line));
  const webgl = browser.map((line) => line.match(/\[spike\] webgl (\{.*\})/)).find(Boolean);

  return {
    webgl: webgl ? JSON.parse(webgl[1]) : null,
    errors: browser.filter((line) => /\[(Browser:ERROR|Browser:PAGEERROR)\]/.test(line)),
    warnings: browser.filter((line) => /\[(Browser:WARN|non-blocking)\]/.test(line)),
    other: browser.filter((line) => !/\[spike\] webgl/.test(line) && !/\[(Browser:ERROR|Browser:PAGEERROR|Browser:WARN|non-blocking)\]/.test(line)),
  };
}

async function render(composition, variant, tag) {
  const name = `${composition}-${variant}${tag ? `.${tag}` : ''}`;
  const libs = await verifyLibs(composition);
  const { work, dir, variablesFile } = await stage(composition, variant);
  try {
    const lintResult = await lint(dir);
    console.error(`lint: ${lintResult.errors} errors, ${lintResult.warnings} warnings${lintResult.findings.map((line) => `\n  ${line}`).join('')}`);
    if (lintResult.errors > 0) {
      throw new Error('lint errors: not rendering');
    }
    await mkdir(OUT, { recursive: true });
    const partial = path.join(work, 'render.mp4');
    const args = renderArgs({ ...SCENE_REQUEST, workers: config.workers }, { compositionDir: dir, output: partial, variablesFile });
    console.error(`$ hyperframes ${args.join(' ')}`);
    const lines = [];
    const memory = memorySampler();
    const started = process.hrtime.bigint();
    const result = await runProcess(config.commands.hyperframes, args, {
      timeoutMs: Number(option('timeout-s') ?? 450) * 1000,
      env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off', HYPERFRAMES_EXTRACT_CACHE_DIR: path.join(work, 'extract-cache') },
      onLine: (line) => {
        lines.push(line);
        if (!line.includes('@hf-progress') && !/[█░]{5,}/.test(line)) {
          console.error(`  ${line}`);
        }
      },
      stdoutLimit: 1024 * 1024,
    });
    const wallS = Number(process.hrtime.bigint() - started) / 1e9;
    const mem = await memory.stop();
    const consoleLines = classify(lines);
    if (result.code !== 0) {
      throw new Error(`render failed after ${wallS.toFixed(1)} s (exit ${result.code ?? result.signal}${result.timedOut ? ', timeout' : ''}): ${result.tail.slice(-8).join(' | ')}`);
    }
    const output = path.join(OUT, `${name}.mp4`);
    await rename(partial, output).catch(async () => {
      await cp(partial, output);
    });
    const video = await probe(output);
    const md5File = path.join(OUT, `${name}.framemd5`);
    await frameMd5(output, md5File);
    const report = {
      composition, variant, tag: tag ?? null,
      wall_s: Number(wallS.toFixed(2)),
      s_per_video_s: Number((wallS / video.duration_s).toFixed(2)),
      frames: video.frames,
      video,
      size_bytes: (await stat(output)).size,
      ...mem,
      webgl: consoleLines.webgl,
      console_errors: consoleLines.errors,
      console_warnings: consoleLines.warnings,
      console_other: consoleLines.other.slice(0, 20),
      lint: lintResult,
      libs,
      args,
      output: path.relative(OUT, output),
      framemd5: path.relative(OUT, md5File),
    };
    await writeFile(path.join(OUT, `${name}.json`), JSON.stringify(report, null, 2));
    console.log(JSON.stringify(report));
  } finally {
    await rm(work, { recursive: true, force: true });
  }
}

/** Stills with `hyperframes snapshot` (the service's snapshot arguments) into <OUT>/snapshots/<composition>-<variant>/. */
async function snapshots(composition, variant, at) {
  await verifyLibs(composition);
  const { work, dir } = await stage(composition, variant);
  try {
    if (composition === 'elevator_3d') {
      // Snapshots take no variables file: the variant goes in as the declared default of the staged copy.
      const html = path.join(dir, 'index.html');
      const source = await readFile(html, 'utf8');
      const declared = /("id":"variant"[^}]*"default":")full(")/;
      if (!declared.test(source)) {
        throw new Error('variant declaration not found in index.html');
      }
      await writeFile(html, source.replace(declared, `$1${variant}$2`));
    }
    const target = path.join(OUT, 'snapshots', `${composition}-${variant}`);
    await rm(target, { recursive: true, force: true });
    await mkdir(target, { recursive: true });
    const args = snapshotArgs({ at }, { compositionDir: dir, outputDir: target });
    const lines = [];
    const started = Date.now();
    const result = await runProcess(config.commands.hyperframes, args, { timeoutMs: 300_000, onLine: (line) => lines.push(line) });
    const consoleLines = classify(lines);
    const files = (await readdir(target)).sort();
    const hashes = {};
    for (const file of files) {
      hashes[file] = (await sha256(path.join(target, file))).slice(0, 16);
    }
    console.log(JSON.stringify({ composition, variant, exit: result.code, seconds: (Date.now() - started) / 1000, files: hashes, webgl: consoleLines.webgl, console_errors: consoleLines.errors, console_warnings: consoleLines.warnings, tail: result.code === 0 ? [] : result.tail.slice(-10) }));
  } finally {
    await rm(work, { recursive: true, force: true });
  }
}

/** `framemd5` lines: `stream, dts, pts, duration, size, hash` (comments start with #). */
async function readFrameMd5(name) {
  const text = await readFile(path.join(OUT, `${name}.framemd5`), 'utf8');

  return text.split('\n').filter((line) => line.trim() !== '' && !line.startsWith('#')).map((line) => {
    const parts = line.split(',').map((part) => part.trim());

    return { pts: Number(parts[2]), hash: parts[5] };
  });
}

async function compare(a, b) {
  const [left, right] = await Promise.all([readFrameMd5(a), readFrameMd5(b)]);
  const differing = [];
  for (let index = 0; index < Math.max(left.length, right.length); index += 1) {
    if (left[index]?.hash !== right[index]?.hash) {
      differing.push(index);
    }
  }
  console.log(JSON.stringify({
    a, b, frames_a: left.length, frames_b: right.length,
    identical: differing.length === 0 && left.length === right.length,
    differing_frames: differing.length,
    first_differing_frame: differing[0] ?? null,
    first_differing_time_s: differing.length > 0 ? Number((differing[0] / SCENE_REQUEST.fps).toFixed(3)) : null,
    differing_sample: differing.slice(0, 20),
  }));
}

const positional = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
if (positional[0] === 'compare') {
  if (positional.length !== 3 || !positional.slice(1).every((name) => /^[a-z0-9_.-]+$/.test(name))) {
    usage('compare needs two output names, e.g. elevator_3d-full.run1 elevator_3d-full.run2');
  }
  await compare(positional[1], positional[2]);
} else {
  const [composition, variantArg] = positional;
  if (!COMPOSITIONS[composition]) {
    usage(`unknown composition ${composition ?? ''}`);
  }
  const variant = variantArg ?? COMPOSITIONS[composition][0];
  if (!COMPOSITIONS[composition].includes(variant)) {
    usage(`unknown variant ${variant} (${COMPOSITIONS[composition].join(', ')})`);
  }
  const tag = option('tag');
  if (tag !== undefined && !/^[a-z0-9_-]{1,20}$/.test(tag)) {
    usage('tag must be 1-20 of a-z 0-9 _ -');
  }
  const at = option('snapshot');
  try {
    if (at !== undefined) {
      const times = at.split(',').map(Number);
      if (times.length === 0 || times.some((time) => !Number.isFinite(time) || time < 0 || time > 10)) {
        usage('snapshot times must be seconds between 0 and 10');
      }
      await snapshots(composition, variant, times);
    } else {
      await render(composition, variant, tag);
    }
  } catch (error) {
    console.error(`error: ${error.message}`);
    process.exitCode = 1;
  }
}
