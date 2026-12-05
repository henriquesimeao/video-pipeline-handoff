/**
 * Stand-in for the external tools in tests: `node fake-tools.mjs <tool> ...args`.
 * Every call appends `{tool, args}` to $FAKE_CALLS_FILE (one JSON per line) when set.
 *
 * FAKE_HF_MODE: `ok` (default), `fail` (exit 3 with stderr), `slow` (sleeps 30 s), `empty` (exit 0, no file).
 * FAKE_HF_SLEEP_MS: extra sleep before a render or snapshot does its work (any mode).
 * FAKE_PID_FILE: a render or snapshot writes its pid there when it starts.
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

if (tool === 'ffprobe') {
  console.log('3.000000');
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
