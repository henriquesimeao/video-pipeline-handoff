import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { runProcess } from '../../lib/process.mjs';

/**
 * Sample media for template tests and previews, generated with FFmpeg (no binary files in the repository):
 * a 16:9 JPEG photo stand-in (like the Gemini images, decision 87), a square technical-illustration stand-in
 * and a transparent PNG logo.
 */

const TIMEOUT_MS = 60_000;

async function ffmpeg(command, args) {
  const result = await runProcess(command, ['-hide_banner', '-loglevel', 'error', '-y', ...args], { timeoutMs: TIMEOUT_MS });
  if (result.code !== 0) {
    throw new Error(`ffmpeg failed (${result.code ?? result.signal}): ${result.tail.join(' | ')}`);
  }
}

/**
 * @param {string[]} command ffmpeg command
 * @param {string} dir output folder
 * @returns {Promise<{photo: string, diagram: string, logo: string, clip: string}>} absolute paths; `clip` is a 4 s,
 *   25 fps, 960×720 (4:3, so the cover crop shows) H.264 MP4 with a sine sound track, like a bank clip (100 frames)
 */
export async function makeSampleMedia(command, dir) {
  await mkdir(dir, { recursive: true });
  const photo = path.join(dir, 'photo.jpg');
  const diagram = path.join(dir, 'diagram.jpg');
  const logo = path.join(dir, 'logo.png');
  const clip = path.join(dir, 'clip.mp4');
  await ffmpeg(command, ['-f', 'lavfi', '-i', 'testsrc2=size=1920x1080:rate=1', '-frames:v', '1', '-q:v', '3', photo]);
  await ffmpeg(command, ['-f', 'lavfi', '-i', 'mandelbrot=size=1024x1024:rate=1', '-frames:v', '1', '-q:v', '3', diagram]);
  await ffmpeg(command, [
    '-f', 'lavfi', '-i', 'color=c=0xf59e0b@1.0:size=256x256:rate=1,format=rgba,geq=r=245:g=158:b=11:a=\'if(lt(hypot(X-128,Y-128),110),255,0)\'',
    '-frames:v', '1', logo,
  ]);
  await ffmpeg(command, [
    '-f', 'lavfi', '-i', 'testsrc2=size=960x720:rate=25:duration=4', '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=4',
    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '18', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', clip,
  ]);

  return { photo, diagram, logo, clip };
}
