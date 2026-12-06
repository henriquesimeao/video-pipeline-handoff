/**
 * Dev preview of a scene template (or a fixture), outside the HTTP service:
 *
 *   docker compose run --rm --no-deps renderer node bin/preview-template.mjs <key> [options] > still.png
 *
 * Options:
 *   --at=<s>          time of the still (default 1.5); with --sheet, a comma list
 *   --duration=<s>    scene length written into every data-duration (default 4)
 *   --vars=<json>     variables (merged over sample values: image/logo point at generated sample media)
 *   --render          render the scene to MP4 instead and print the render time and ffprobe (no PNG on stdout)
 *   --frame=<s>       with --render: write that frame of the rendered MP4 as PNG to stdout
 *   --fixture         <key> is a folder under fixtures/ instead of a template
 *
 * The still's PNG bytes go to stdout (logs to stderr), so it can be redirected to a file on the host.
 */
import { cp, mkdtemp, readFile, rm, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { renderArgs, snapshotArgs, snapshotFileName } from '../lib/args.mjs';
import { ClipFitter } from '../lib/clip.mjs';
import { framesForDuration, installVendor, stageWithVariables } from '../lib/composition.mjs';
import { loadConfig } from '../lib/config.mjs';
import { LOTTIE_TEMPLATE } from '../lib/lottie.mjs';
import { MediaProber } from '../lib/probe.mjs';
import { runProcess } from '../lib/process.mjs';
import { stageTemplate } from '../lib/templates.mjs';
import { writeLottieFixtures } from '../tests/support/lottie-fixtures.mjs';
import { makeSampleMedia } from '../tests/support/sample-media.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const option = (name) => process.argv.find((arg) => arg.startsWith(`--${name}=`))?.slice(name.length + 3);
const flag = (name) => process.argv.includes(`--${name}`);
const key = process.argv.slice(2).find((arg) => !arg.startsWith('--'));
const at = Number(option('at') ?? 1.5);
const durationS = Number(option('duration') ?? 4);
const log = (line) => process.stderr.write(`${line}\n`);

if (!key || !/^[a-z0-9_-]+$/.test(key) || !Number.isFinite(at) || !(durationS > 0)) {
  log('usage: node bin/preview-template.mjs <key> [--at=1.5] [--duration=4] [--vars=<json>] [--render] [--fixture]');
  process.exit(2);
}

const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });
const work = await mkdtemp(path.join(tmpdir(), 'preview-'));

try {
  const media = await makeSampleMedia(config.commands.ffmpeg, path.join(work, 'sample'));
  const lottie = await writeLottieFixtures(path.join(work, 'sample-lottie'));
  let dir = path.join(work, 'scene');
  if (flag('fixture')) {
    await cp(path.join(root, 'fixtures', key), dir, { recursive: true });
    await cp(media.photo, path.join(dir, 'media', 'image.jpg'));
    await cp(media.logo, path.join(dir, 'media', 'logo.png'));
  } else {
    await stageTemplate({
      key, targetDir: dir, durationS,
      media: { 'image.jpg': key === 'labeled_diagram' ? media.diagram : media.photo, 'logo.png': media.logo, 'clip.mp4': media.clip, 'animation.json': lottie.json, 'animation.lottie': lottie.lottie },
    });
  }
  const variables = {
    duration_s: durationS,
    image: 'media/image.jpg',
    logo: 'media/logo.png',
    ...(key === 'character_clip' && !flag('fixture') ? { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 } : {}),
    // The generated test animation: 60 frames at 30 fps, a grey ramp (tests/support/lottie-fixtures.mjs).
    ...(key === 'lottie' && !flag('fixture') ? { animation: 'media/animation.json', animation_frames: 60, animation_fps: 30, loopable: false, layout: 'full' } : {}),
    ...JSON.parse(option('vars') ?? '{}'),
  };
  if (key === 'character_clip' && !flag('fixture')) {
    // What the service does before rendering a clip scene: a copy of the folder with the fitted clip (lib/clip.mjs).
    const clips = new ClipFitter({ ffmpeg: config.commands.ffmpeg, prober: new MediaProber({ ffprobe: config.commands.ffprobe }) });
    ({ dir } = await clips.stage({
      compositionDir: dir, targetDir: path.join(work, 'fitted'), variables, sceneFrames: framesForDuration(durationS, 30), fps: 30, page: 'index.html', timeoutMs: 120_000,
    }));
  }
  await installVendor(dir, config.gsapFile, key === LOTTIE_TEMPLATE ? { dotlottieDir: config.dotlottieDir } : {});

  if (flag('render')) {
    const variablesFile = path.join(work, 'variables.json');
    await (await import('node:fs/promises')).writeFile(variablesFile, JSON.stringify(variables));
    const output = path.join(work, 'scene.mp4');
    const args = renderArgs({ composition: 'index.html', fps: 30, workers: 1, quality: 'high', videoBitrate: '20M' }, { compositionDir: dir, output, variablesFile });
    const started = Date.now();
    const result = await runProcess(config.commands.hyperframes, args, { timeoutMs: 600_000, env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off', HYPERFRAMES_EXTRACT_CACHE_DIR: path.join(work, 'extract-cache') } });
    const seconds = ((Date.now() - started) / 1000).toFixed(1);
    if (result.code !== 0) {
      log(result.tail.join('\n'));
      log(`render failed after ${seconds} s`);
      process.exitCode = 1;
    } else {
      log(`render time: ${seconds} s, size: ${(await stat(output)).size} bytes`);
      const probe = await runProcess(config.commands.ffprobe, ['-v', 'error', '-select_streams', 'v:0',
        '-show_entries', 'stream=codec_name,profile,width,height,r_frame_rate,nb_frames,pix_fmt,color_space,color_primaries,color_transfer,color_range:format=duration',
        '-of', 'default=noprint_wrappers=1', output], { timeoutMs: 30_000 });
      log(probe.stdout.trimEnd());
      if (option('frame') !== undefined) {
        // One frame of the rendered video as PNG on stdout (checks what the video shows, not only the snapshot path).
        const frame = path.join(work, 'frame.png');
        await runProcess(config.commands.ffmpeg, ['-v', 'error', '-ss', String(Number(option('frame'))), '-i', output, '-frames:v', '1', frame], { timeoutMs: 30_000 });
        process.stdout.write(await readFile(frame));
      }
    }
  } else {
    const staged = await stageWithVariables(dir, path.join(work, 'staging'), variables);
    const outputDir = path.join(work, 'stills');
    const result = await runProcess(config.commands.hyperframes, snapshotArgs({ at: [at] }, { compositionDir: staged.dir, outputDir }), { timeoutMs: 120_000 });
    if (result.code !== 0) {
      log(result.tail.join('\n'));
      process.exitCode = 1;
    } else {
      process.stdout.write(await readFile(path.join(outputDir, snapshotFileName(at))));
    }
  }
} finally {
  await rm(work, { recursive: true, force: true });
}
