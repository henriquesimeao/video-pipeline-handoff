/**
 * Lints every scene template the way T14c will use it (staged scene folder: index.html with the scene length,
 * _shared/, media/), plus the template folder itself; for character_clip also the copy the service renders (fitted
 * clip, real <video> source):
 *
 *   docker compose run --rm --no-deps renderer node bin/lint-templates.mjs [key…]
 *
 * Exit 1 when any lint reports an error or a warning.
 */
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { ClipFitter } from '../lib/clip.mjs';
import { installVendor } from '../lib/composition.mjs';
import { loadConfig } from '../lib/config.mjs';
import { LOTTIE_TEMPLATE } from '../lib/lottie.mjs';
import { MediaProber } from '../lib/probe.mjs';
import { runProcess } from '../lib/process.mjs';
import { TEMPLATE_KEYS, TEMPLATES_ROOT, stageTemplate } from '../lib/templates.mjs';
import { writeLottieFixtures } from '../tests/support/lottie-fixtures.mjs';
import { makeSampleMedia } from '../tests/support/sample-media.mjs';

const config = loadConfig({ ...process.env, RENDERER_TOKEN: process.env.RENDERER_TOKEN || 'x'.repeat(16) });
const keys = process.argv.slice(2).length > 0 ? process.argv.slice(2) : TEMPLATE_KEYS;
const work = await mkdtemp(path.join(tmpdir(), 'lint-templates-'));
let failed = false;

try {
  const media = await makeSampleMedia(config.commands.ffmpeg, path.join(work, 'sample'));
  const lottie = await writeLottieFixtures(path.join(work, 'sample-lottie'));
  const clips = new ClipFitter({ ffmpeg: config.commands.ffmpeg, prober: new MediaProber({ ffprobe: config.commands.ffprobe }) });
  const mediaFor = (key) => {
    if (key === 'character_clip') {
      return { 'clip.mp4': media.clip, 'logo.png': media.logo };
    }
    if (key === LOTTIE_TEMPLATE) {
      return { 'animation.json': lottie.json, 'logo.png': media.logo };
    }

    return { 'image.jpg': media.photo, 'logo.png': media.logo };
  };
  for (const key of keys) {
    const staged = await stageTemplate({ key, targetDir: path.join(work, key), durationS: 4, media: mediaFor(key) });
    const dirs = [[staged, 'staged scene'], [path.join(TEMPLATES_ROOT, key, 'landscape'), 'template folder']];
    if (key === 'character_clip') {
      // What the service renders: the copy with the fitted clip and its path written over the placeholder.
      const { dir } = await clips.stage({
        compositionDir: staged, targetDir: path.join(work, `${key}-fitted`), variables: { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 },
        sceneFrames: 120, fps: 30, page: 'index.html', timeoutMs: 120_000,
      });
      await installVendor(dir, config.gsapFile);
      dirs.push([dir, 'service copy with the fitted clip']);
    } else {
      await installVendor(staged, config.gsapFile, key === LOTTIE_TEMPLATE ? { dotlottieDir: config.dotlottieDir } : {});
    }
    for (const [dir, label] of dirs) {
      const result = await runProcess(config.commands.hyperframes, ['lint', '--json', dir], { timeoutMs: 60_000 });
      let findings;
      try {
        findings = JSON.parse(result.stdout);
      } catch {
        console.log(`${key}: lint output is not JSON (exit ${result.code}): ${result.tail.join(' | ')}`);
        failed = true;
        continue;
      }
      const errors = findings.errorCount ?? 0;
      const warnings = findings.warningCount ?? 0;
      console.log(`${key} (${label}): ${errors} errors, ${warnings} warnings`);
      for (const finding of findings.findings ?? []) {
        console.log(`  ${finding.severity} ${finding.code}: ${finding.message}`);
      }
      failed ||= result.code !== 0 || errors > 0 || warnings > 0;
    }
  }
} finally {
  await rm(work, { recursive: true, force: true });
}
process.exitCode = failed ? 1 : 0;
