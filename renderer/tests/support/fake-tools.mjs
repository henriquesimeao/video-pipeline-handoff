/**
 * Stand-in for the external tools in tests: `node fake-tools.mjs <tool> ...args`.
 * Every call appends `{tool, args}` to $FAKE_CALLS_FILE (one JSON per line) when set.
 *
 * FAKE_HF_MODE: `ok` (default), `fail` (exit 3 with stderr), `slow` (sleeps 30 s), `empty` (exit 0, no file).
 * FAKE_HF_SLEEP_MS: extra sleep before a render, snapshot or ffmpeg step does its work (any mode).
 * FAKE_PID_FILE: a render, snapshot or ffmpeg step writes its pid there when it starts.
 * FAKE_FF_FAIL_ON: an ffmpeg call with an argument containing this text exits 1.
 * ffmpeg (assembly steps) prints `-progress` lines, a loudnorm JSON block or an ebur128 summary when asked, and
 * writes `fake mp4 duration=<s>` to its output; ffprobe answers the assembly probes (see the branches below).
 */
import { appendFileSync, copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const [tool, ...args] = process.argv.slice(2);
const mode = process.env.FAKE_HF_MODE ?? 'ok';

if (process.env.FAKE_CALLS_FILE) {
  appendFileSync(process.env.FAKE_CALLS_FILE, JSON.stringify({ tool, args }) + '\n');
}

/** Value of `--name=value` or `--name value`. */
function option(name) {
  const inline = args.find((arg) => arg.startsWith(`${name}=`));
  if (inline !== undefined) {
    return inline.slice(name.length + 1);
  }
  const index = args.indexOf(name);
  return index === -1 ? undefined : args[index + 1];
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function startWork() {
  if (process.env.FAKE_PID_FILE) {
    writeFileSync(process.env.FAKE_PID_FILE, String(process.pid));
  }
  const extra = Number(process.env.FAKE_HF_SLEEP_MS ?? 0);
  if (extra > 0) {
    await sleep(extra);
  }
  if (mode === 'slow') {
    await sleep(30_000);
  }
}

if (tool === 'ffprobe' && args.includes('json') && args.some((arg) => arg.includes('codec_name'))) {
  // Video probe of the assembly: "portrait" in the name → 1080x1920, "fps25" → 25 fps, "broken" → unreadable;
  // files written by the fake ffmpeg carry their duration.
  const file = args.at(-1);
  if (file.includes('broken')) {
    console.error(`${file}: Invalid data found when processing input`);
    process.exit(1);
  }
  let duration = '2.000000';
  try {
    duration = /duration=([\d.]+)/.exec(readFileSync(file, 'utf8'))?.[1] ?? duration;
  } catch {
    // not readable as text: keep the default
  }
  const portrait = file.includes('portrait');
  console.log(JSON.stringify({
    streams: [{ codec_name: 'h264', profile: 'High', width: portrait ? 1080 : 1920, height: portrait ? 1920 : 1080, r_frame_rate: file.includes('fps25') ? '25/1' : '30/1', pix_fmt: 'yuv420p' }],
    format: { duration },
  }));
} else if (tool === 'ffprobe' && args.includes('json') && args.some((arg) => arg.includes('codec_type'))) {
  const file = args.at(-1);
  const named = /-(\d+(?:\.\d+)?)s\.[a-z0-9]+$/.exec(file)?.[1];
  console.log(JSON.stringify(file.includes('noaudio') ? { streams: [], format: {} } : { streams: [{ codec_type: 'audio' }], format: { duration: named ?? '6.000000' } }));
} else if (tool === 'ffprobe' && args.includes('packet=flags')) {
  console.log(Array.from({ length: 32 }, (_, index) => (index % 15 === 0 ? 'K__' : '___')).join('\n'));
} else if (tool === 'ffprobe') {
  console.log('3.000000');
} else if (tool === 'ffmpeg' && args[0] !== '-version') {
  await startWork();
  const failOn = process.env.FAKE_FF_FAIL_ON;
  if (failOn && args.some((arg) => arg.includes(failOn))) {
    console.error('Error: fake ffmpeg failure');
    process.exit(1);
  }
  if (args.includes('-progress')) {
    for (const microseconds of [1_000_000, 3_000_000]) {
      console.log(`out_time_us=${microseconds}\nprogress=continue`);
    }
    console.log('out_time_us=N/A\nprogress=end');
  }
  console.error('fake ffmpeg: working');
  if (args.some((arg) => arg.includes('print_format=json'))) {
    console.error('[Parsed_loudnorm_0 @ 0xfake] ');
    console.error(JSON.stringify({
      input_i: '-20.50', input_tp: '-4.20', input_lra: '6.10', input_thresh: '-31.00',
      output_i: '-14.00', output_tp: '-1.50', output_lra: '5.00', output_thresh: '-24.50',
      normalization_type: 'dynamic', target_offset: '0.10',
    }, null, 1));
  }
  if (args.some((arg) => arg.includes('ebur128'))) {
    console.error('[Parsed_ebur128_0 @ 0xfake] Summary:\n\n  Integrated loudness:\n    I:         -14.1 LUFS\n    Threshold: -24.5 LUFS\n\n'
      + '  Loudness range:\n    LRA:         4.8 LU\n\n  True peak:\n    Peak:       -1.4 dBFS');
  }
  const output = args.at(-1);
  if (output !== '-') {
    let duration = '0';
    const list = args[args.indexOf('-i') + 1];
    if (args.includes('concat')) {
      duration = String(readFileSync(list, 'utf8').split('\n').filter((line) => line.startsWith('file ')).length * 2);
    } else if (args.includes('-t')) {
      duration = args[args.indexOf('-t') + 1];
    }
    writeFileSync(output, `fake mp4 duration=${duration}`);
  }
} else if (tool === 'ffmpeg') {
  console.log('ffmpeg version n8.0.1-fake Copyright (c) the FFmpeg developers');
} else if (tool === 'chromium') {
  console.log('Chromium 149.0.7827.0');
} else if (tool === 'hyperframes' && args[0] === '--version') {
  console.log('0.10.15');
} else if (tool === 'hyperframes' && args[0] === 'render') {
  for (let line = 1; line <= 60; line += 1) {
    console.log(`log line ${line}`);
  }
  console.log('@hf-progress {"code":"capture","done":45,"total":90,"pct":50}');
  await startWork();
  if (mode === 'fail') {
    console.error('Error: composition failed to load');
    process.exit(3);
  }
  if (mode !== 'empty') {
    const output = option('--output');
    const variablesFile = option('--variables-file');
    writeFileSync(output, `fake mp4 ${variablesFile ? readFileSync(variablesFile, 'utf8') : ''}`);
  }
  console.log('@hf-progress {"code":"assemble","pct":100}');
} else if (tool === 'hyperframes' && args[0] === 'snapshot') {
  await startWork();
  if (mode === 'fail') {
    console.error('Error: snapshot failed');
    process.exit(3);
  }
  const dir = args[1];
  const output = option('--output');
  mkdirSync(output, { recursive: true });
  for (const time of option('--at').split(',')) {
    writeFileSync(path.join(output, `at-${Number(Number(time).toFixed(3))}s.png`), 'fake png');
  }
  // Lets tests see which page the snapshot opened (staged copy with variables, or the original).
  copyFileSync(path.join(dir, 'index.html'), path.join(output, 'seen-index.html'));
  writeFileSync(path.join(output, 'seen-dir.txt'), dir);
} else {
  console.error(`fake-tools: unknown call ${tool} ${args.join(' ')}`);
  process.exit(64);
}
