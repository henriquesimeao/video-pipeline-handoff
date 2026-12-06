/**
 * Dev comparison of the two engines on one scene template (decision 102), outside the HTTP service:
 *
 *   docker compose run --rm --no-deps -T renderer node bin/compare-engines.mjs <key> [options] > side-by-side.png
 *
 * Renders the template with HyperFrames and with Remotion (same variables, same length) and writes the frame at
 * `--at` of both videos side by side (HyperFrames left, Remotion right, 1920×1080 each) as PNG to stdout.
 * Render times, sizes and the SSIM/PSNR of the two frames go to stderr.
 *
 * Options:
 *   --at=<s>          time of the frame (default: half of the scene)
 *   --duration=<s>    scene length (default 4; rounded to whole frames at 30 fps)
 *   --vars=<json>     variables (merged over the sample values the template tests use)
 */
import { copyFile, mkdir, mkdtemp, readFile, rm, stat, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { remotionArgs, remotionJob, renderArgs, REMOTION_TEMPLATES } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { loadConfig, REMOTION_CHILD } from '../lib/config.mjs';
import { runProcess } from '../lib/process.mjs';
import { framesToSeconds, stageTemplate } from '../lib/templates.mjs';
import { makeSampleMedia } from '../tests/support/sample-media.mjs';

const option = (name) => process.argv.find((arg) => arg.startsWith(`--${name}=`))?.slice(name.length + 3);
const key = process.argv.slice(2).find((arg) => !arg.startsWith('--'));
const fps = 30;
const frames = Math.round(Number(option('duration') ?? 4) * fps);
const at = Number(option('at') ?? frames / fps / 2);
const log = (line) => process.stderr.write(`${line}\n`);

if (!REMOTION_TEMPLATES.includes(key) || !(frames >= 1) || !(at >= 0 && at < frames / fps)) {
  log(`usage: node bin/compare-engines.mjs <${REMOTION_TEMPLATES.join('|')}> [--at=2] [--duration=4] [--vars=<json>] > out.png`);
  process.exit(2);
}

const SAMPLES = {
  image_motion: { image: 'media/image.jpg', motion: 'pan_left' },
  timeline: { year: '1854', label: 'Elisha Otis demonstrates the safety brake', section: 'History' },
  labeled_diagram: { image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl', section: 'How it works' },
  narrator_card: { channel_name: 'Everyday Engineering', section: 'How it works' },
};

const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });
const work = await mkdtemp(path.join(tmpdir(), 'compare-'));

async function timed(label, command, args, env) {
  const started = Date.now();
  const result = await runProcess(command, args, { timeoutMs: 900_000, env });
  const seconds = ((Date.now() - started) / 1000).toFixed(1);
  if (result.code !== 0) {
    log(result.tail.join('\n'));
    throw new Error(`${label} failed after ${seconds} s`);
  }
  log(`${label}: ${seconds} s`);
}

try {
  const sample = await makeSampleMedia(config.commands.ffmpeg, path.join(work, 'sample'));
  const image = key === 'labeled_diagram' ? sample.diagram : sample.photo;
  const variables = {
    fade_in_ms: 300, fade_out_ms: 300, color_primary: '#f59e0b', logo: 'media/logo.png',
    on_screen_text: 'The brake engages if the rope snaps', ...SAMPLES[key],
    ...JSON.parse(option('vars') ?? '{}'), duration_s: Number(framesToSeconds(frames, fps)),
  };

  const hfDir = path.join(work, 'hf');
  await stageTemplate({ key, targetDir: hfDir, durationS: Number(framesToSeconds(frames, fps)), media: { 'image.jpg': image, 'logo.png': sample.logo } });
  await installVendor(hfDir, config.gsapFile);
  const variablesFile = path.join(work, 'variables.json');
  await writeFile(variablesFile, JSON.stringify(variables));
  const hfVideo = path.join(work, 'hyperframes.mp4');
  await timed('hyperframes render', config.commands.hyperframes,
    renderArgs({ composition: 'index.html', fps, workers: 1, quality: 'high', videoBitrate: '20M' }, { compositionDir: hfDir, output: hfVideo, variablesFile }),
    { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' });

  const rmDir = path.join(work, 'rm');
  await mkdir(path.join(rmDir, 'media'), { recursive: true });
  await copyFile(image, path.join(rmDir, 'media', 'image.jpg'));
  await copyFile(sample.logo, path.join(rmDir, 'media', 'logo.png'));
  const rmVideo = path.join(work, 'remotion.mp4');
  const jobFile = path.join(work, 'remotion-job.json');
  await writeFile(jobFile, JSON.stringify(remotionJob(
    { template: key, fps, frames, quality: null, videoBitrate: '20M', variables },
    { bundleDir: config.remotionBundleDir, compositionDir: rmDir, output: rmVideo, browserExecutable: config.commands.chromium?.[0] ?? null, concurrency: config.remotionConcurrency, timeoutMs: 900_000 },
  )));
  await timed('remotion render', config.commands.remotion ?? [process.execPath, REMOTION_CHILD], remotionArgs(jobFile));
  log(`sizes: hyperframes ${(await stat(hfVideo)).size} bytes, remotion ${(await stat(rmVideo)).size} bytes`);

  const frame = Math.min(frames - 1, Math.round(at * fps));
  const pngs = {};
  for (const [engine, video] of [['hyperframes', hfVideo], ['remotion', rmVideo]]) {
    pngs[engine] = path.join(work, `${engine}.png`);
    await runProcess(config.commands.ffmpeg, ['-v', 'error', '-y', '-i', video, '-vf', `select=eq(n\\,${frame})`, '-frames:v', '1', pngs[engine]], { timeoutMs: 60_000 });
  }
  const ssim = await runProcess(config.commands.ffmpeg, ['-hide_banner', '-nostats', '-i', pngs.hyperframes, '-i', pngs.remotion, '-lavfi', 'ssim', '-f', 'null', '-'], { timeoutMs: 60_000 });
  log(`frame ${frame}: ${ssim.tail.find((line) => line.includes('SSIM')) ?? 'no SSIM'}`);
  const output = path.join(work, 'side-by-side.png');
  await runProcess(config.commands.ffmpeg, ['-v', 'error', '-y', '-i', pngs.hyperframes, '-i', pngs.remotion, '-filter_complex', 'hstack=inputs=2', output], { timeoutMs: 60_000 });
  process.stdout.write(await readFile(output));
} finally {
  await rm(work, { recursive: true, force: true });
}
