/**
 * Stand-in for the external tools in tests: `node fake-tools.mjs <tool> ...args`.
 * Every call appends `{tool, args}` to $FAKE_CALLS_FILE (one JSON per line) when set.
 *
 * FAKE_HF_MODE: `ok` (default), `fail` (exit 3 with stderr), `slow` (sleeps 30 s), `empty` (exit 0, no file).
 * FAKE_HF_PAGE_LINES: lines a render prints on stderr (the page console as HyperFrames forwards it).
 * FAKE_LINT_JSON: what `hyperframes lint --json` prints (default: no findings); FAKE_LINT_SEEN_FILE records the folder.
 * FAKE_HF_SLEEP_MS: extra sleep before a render, snapshot or ffmpeg step does its work (any mode).
 * FAKE_HF_SEEN_FILE: a render records the folder it opened and what it held; FAKE_HF_DOTDIR=1: a render leaves
 * `.hyperframes/` in that folder (as the real CLI does); the seen file also records the TMPDIR it got.
 * FAKE_HF_TMP_BYTES: a render or snapshot writes a file of that many bytes into os.tmpdir() (a page filling Chrome's
 * profile); a snapshot writes the TMPDIR it got to `seen-tmpdir.txt` in its output folder.
 * FAKE_PID_FILE: a render, snapshot or ffmpeg step writes its pid there when it starts.
 * FAKE_FF_FAIL_ON: an ffmpeg call with an argument containing this text exits 1.
 * FAKE_FF_FRAME_DELTA: frames added to the concatenated video (e.g. -1 to simulate a dropped frame).
 * FAKE_MUSIC_LUFS: integrated loudness reported for a single-file measure of a file named like music (default -10).
 * FAKE_LOUDNORM_TYPE: normalization type of every loudnorm block (default: linear when `linear=true`, else dynamic).
 * FAKE_EBUR128_I, FAKE_EBUR128_PEAK: integrated loudness and true peak of the ebur128 summary (default -14.1, -1.4).
 * FAKE_FFPROBE_FAIL_ON: an ffprobe call whose file path contains this text exits 1.
 * FAKE_NO_PACKET_COUNT=1: the `-count_packets` ffprobe answers without a count (the frame count is decoded instead).
 * A media-probe ffprobe (clips) reads the file text: `#EXTM3U` at the start is format `hls` (refused, as the real
 * ffprobe does, when `-format_whitelist` leaves it out); the word `cover` puts an attached picture as stream 0;
 * 24000/1001 and 30000/1001 fps are reported as the exact ratio.
 * FAKE_REMOTION_FRAME_DELTA: frames added to what the fake Remotion render writes (e.g. -1).
 * remotion (`--version`, `render --job=<file>`) stands in for bin/remotion-render.mjs; FAKE_HF_MODE and
 * FAKE_HF_SLEEP_MS / FAKE_PID_FILE apply to it too.
 * ffmpeg (assembly steps) prints `-progress` lines, a loudnorm JSON block or an ebur128 summary when asked, and
 * writes `fake mp4 duration=<s> frames=<n>` to its output; ffprobe answers the assembly probes (see the branches below).
 */
import { spawn } from 'node:child_process';
import { appendFileSync, copyFileSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

const [tool, ...args] = process.argv.slice(2);
const mode = process.env.FAKE_HF_MODE ?? 'ok';

if (process.env.FAKE_CALLS_FILE) {
  appendFileSync(process.env.FAKE_CALLS_FILE, JSON.stringify({ tool, args }) + '\n');
}

if (tool === 'ffprobe' && process.env.FAKE_FFPROBE_FAIL_ON && args.at(-1)?.includes(process.env.FAKE_FFPROBE_FAIL_ON)) {
  console.error(`${args.at(-1)}: moov atom not found`);
  process.exit(1);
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

/** What the fake ffprobe reports for a file (see the media-probe branch below). */
function fakeMediaSpec(file) {
  let content = '';
  try {
    content = readFileSync(file, 'utf8');
  } catch {
    // keep the defaults
  }
  let json = {};
  if (content.trimStart().startsWith('{')) {
    try {
      json = JSON.parse(content);
    } catch {
      json = {};
    }
  }
  const token = (name) => new RegExp(`\\b${name}=([\\d.]+)`).exec(content)?.[1];
  const fps = Number(json.fps ?? token('fps') ?? 30);
  const framesGiven = json.frames ?? token('frames');
  const duration = Number(json.duration ?? token('duration') ?? (framesGiven === undefined ? 2 : Number(framesGiven) / fps));
  const frames = Number(framesGiven ?? Math.round(duration * fps));
  // NTSC rates are reported as the exact ratio (30000/1001), the way real files carry them.
  const ntsc = [[24000, 1001], [30000, 1001], [60000, 1001]].find(([num, den]) => Math.abs(num / den - fps) < 0.0015);
  const rate = ntsc ? `${ntsc[0]}/${ntsc[1]}` : Number.isInteger(fps) ? `${fps}/1` : `${Math.round(fps * 1000)}/1000`;

  return {
    video: json.video !== false && !/\bnovideo\b/.test(content),
    audio: json.audio === true || /\baudio\b/.test(content),
    nb: json.nb_frames !== false && !/\bnonb\b/.test(content),
    // `cover`: an attached picture is stream 0 and the video stream 1 (an MP3-style cover in an MP4).
    cover: /\bcover\b/.test(content),
    // A playlist is what ffprobe would call `hls`; anything else is an MP4.
    format: content.startsWith('#EXTM3U') ? 'hls,applehttp' : (json.format_name ?? 'mov,mp4,m4a,3gp,3g2,mj2'),
    codec: json.codec ?? 'h264',
    width: Number(json.width ?? token('width') ?? 1920),
    height: Number(json.height ?? token('height') ?? 1080),
    pix_fmt: json.pix_fmt ?? 'yuv420p',
    rate,
    frames,
    duration,
  };
}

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

if (tool === 'ffprobe' && args.some((arg) => arg.includes('avg_frame_rate'))) {
  // Media probe (lib/probe.mjs mediaProbeArgs; POST /probe and the clip fitting). The file may be JSON
  // ({codec, width, height, fps, frames, duration, pix_fmt, audio, video: false, nb_frames: false}) or text with
  // `key=value` tokens (`frames=`, `fps=`, `width=`, `height=`, `duration=`) and the word `audio`, as the fake
  // ffmpeg writes; `nb_frames: false` / the word `nonb` leaves out nb_frames (the count path); `video: false` /
  // the word `novideo` gives audio only. FAKE_PROBE_SLEEP_MS sleeps first.
  if (Number(process.env.FAKE_PROBE_SLEEP_MS ?? 0) > 0) {
    await sleep(Number(process.env.FAKE_PROBE_SLEEP_MS));
  }
  const spec = fakeMediaSpec(args.at(-1));
  // The real ffprobe fails on a file whose demuxer is not in `-format_whitelist`.
  const whitelist = args.includes('-format_whitelist') ? args[args.indexOf('-format_whitelist') + 1].split(',') : null;
  if (whitelist && !spec.format.split(',').some((name) => whitelist.includes(name))) {
    console.error(`${args.at(-1)}: Invalid data found when processing input`);
    process.exit(1);
  }
  const streams = [];
  if (spec.video && spec.cover) {
    streams.push({
      index: 0, codec_type: 'video', codec_name: 'mjpeg', width: 600, height: 600, pix_fmt: 'yuvj420p',
      avg_frame_rate: '0/0', r_frame_rate: '90000/1', disposition: { attached_pic: 1 },
    });
  }
  if (spec.video) {
    streams.push({
      index: streams.length, codec_type: 'video', codec_name: spec.codec, width: spec.width, height: spec.height, pix_fmt: spec.pix_fmt,
      avg_frame_rate: spec.rate, r_frame_rate: spec.rate, ...(spec.nb ? { nb_frames: String(spec.frames) } : {}),
      duration: String(spec.duration), disposition: { attached_pic: 0 },
    });
  }
  if (spec.audio) {
    streams.push({ index: streams.length, codec_type: 'audio', codec_name: 'aac', disposition: { attached_pic: 0 } });
  }
  console.log(JSON.stringify({ streams, format: { duration: String(spec.duration), format_name: spec.format } }));
} else if (tool === 'ffprobe' && args.some((arg) => arg.includes('nb_read_packets') || arg.includes('nb_read_frames'))) {
  // Frame count of lib/probe.mjs countPacketsArgs / countFramesArgs: the spec's frames (FAKE_COUNT_SLEEP_MS sleeps
  // first; FAKE_NO_PACKET_COUNT makes the packet count come back empty, so the decoding count is used). The call
  // is recorded with the stream it was asked to select (`-select_streams`).
  if (Number(process.env.FAKE_COUNT_SLEEP_MS ?? 0) > 0) {
    await sleep(Number(process.env.FAKE_COUNT_SLEEP_MS));
  }
  const field = args.some((arg) => arg.includes('nb_read_packets')) ? 'nb_read_packets' : 'nb_read_frames';
  const empty = field === 'nb_read_packets' && process.env.FAKE_NO_PACKET_COUNT === '1';
  console.log(JSON.stringify({ streams: [empty ? {} : { [field]: String(fakeMediaSpec(args.at(-1)).frames) }] }));
} else if (tool === 'ffprobe' && args.some((arg) => arg.includes('codec_type,codec_name'))) {
  // Output check of a Remotion render (lib/remotion.mjs probeOutputArgs): a 1920x1080 30 fps yuv420p H.264 stream
  // with the `duration=`/`frames=` the fake child wrote, no audio; FAKE_REMOTION_PROBE (JSON) overrides fields
  // (`codec_name`, `width`, `height`, `r_frame_rate`, `pix_fmt`) and `audio: true` adds an audio stream.
  const file = args.at(-1);
  let content = '';
  try {
    content = readFileSync(file, 'utf8');
  } catch {
    // keep the defaults
  }
  const duration = /duration=([\d.]+)/.exec(content)?.[1] ?? '2.000000';
  const frames = /frames=(\d+)/.exec(content)?.[1] ?? String(Math.round(Number(duration) * 30));
  const { audio, ...overrides } = JSON.parse(process.env.FAKE_REMOTION_PROBE || '{}');
  const streams = [{ codec_type: 'video', codec_name: 'h264', profile: 'High', width: 1920, height: 1080, r_frame_rate: '30/1', pix_fmt: 'yuv420p', nb_frames: frames, ...overrides }];
  if (audio) {
    streams.push({ codec_type: 'audio', codec_name: 'aac' });
  }
  console.log(JSON.stringify({ streams, format: { format_name: 'mov,mp4,m4a,3gp,3g2,mj2', duration } }));
} else if (tool === 'ffprobe' && args.includes('json') && args.some((arg) => arg.includes('codec_name'))) {
  // Video probe of the assembly: "portrait" in the name → 1080x1920, "fps25" → 25 fps, "broken" → unreadable,
  // "notmp4" → a Matroska file; files written by the fake ffmpeg (or by tests) may carry `duration=<s>` and
  // `frames=<n>` (default: duration × fps).
  const file = args.at(-1);
  if (file.includes('broken')) {
    console.error(`${file}: Invalid data found when processing input`);
    process.exit(1);
  }
  let content = '';
  try {
    content = readFileSync(file, 'utf8');
  } catch {
    // not readable as text: keep the defaults
  }
  const duration = /duration=([\d.]+)/.exec(content)?.[1] ?? '2.000000';
  const fps = file.includes('fps25') ? 25 : 30;
  const frames = /frames=(\d+)/.exec(content)?.[1] ?? String(Math.round(Number(duration) * fps));
  const portrait = file.includes('portrait');
  console.log(JSON.stringify({
    streams: [{ codec_name: 'h264', profile: 'High', width: portrait ? 1080 : 1920, height: portrait ? 1920 : 1080, r_frame_rate: `${fps}/1`, pix_fmt: 'yuv420p', nb_frames: frames }],
    format: { format_name: file.includes('notmp4') ? 'matroska,webm' : 'mov,mp4,m4a,3gp,3g2,mj2', duration },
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
    // A single-file measure of a file named like music → FAKE_MUSIC_LUFS (default -10); anything else -20.5.
    const single = args.includes('-af') ? args[args.indexOf('-i') + 1] : '';
    const inputI = /music/.test(single) ? (process.env.FAKE_MUSIC_LUFS ?? '-10.00') : '-20.50';
    console.error('[Parsed_loudnorm_0 @ 0xfake] ');
    console.error(JSON.stringify({
      input_i: inputI, input_tp: '-4.20', input_lra: '6.10', input_thresh: '-31.00',
      output_i: '-14.00', output_tp: '-1.50', output_lra: '5.00', output_thresh: '-24.50',
      normalization_type: process.env.FAKE_LOUDNORM_TYPE ?? (args.some((arg) => arg.includes('linear=true')) ? 'linear' : 'dynamic'),
      target_offset: '0.10',
    }, null, 1));
  }
  if (args.some((arg) => arg.includes('ebur128'))) {
    const integrated = process.env.FAKE_EBUR128_I ?? '-14.1';
    const peak = process.env.FAKE_EBUR128_PEAK ?? '-1.4';
    console.error(`[Parsed_ebur128_0 @ 0xfake] Summary:\n\n  Integrated loudness:\n    I:         ${integrated} LUFS\n    Threshold: -24.5 LUFS\n\n`
      + `  Loudness range:\n    LRA:         4.8 LU\n\n  True peak:\n    Peak:       ${peak} dBFS`);
  }
  const output = args.at(-1);
  if (output !== '-') {
    let content = 'fake mp4 duration=0';
    const list = args[args.indexOf('-i') + 1];
    if (args.includes('concat')) {
      // Frames of the listed scenes (their `frames=`, else duration × 30), plus FAKE_FF_FRAME_DELTA.
      const files = readFileSync(list, 'utf8').split('\n').filter((line) => line.startsWith('file '))
        .map((line) => line.slice(6, -1).replace(/'\\''/g, "'"));
      let frames = 0;
      for (const file of files) {
        const text = readFileSync(file, 'utf8');
        frames += Number(/frames=(\d+)/.exec(text)?.[1] ?? Math.round(Number(/duration=([\d.]+)/.exec(text)?.[1] ?? 2) * 30));
      }
      frames += Number(process.env.FAKE_FF_FRAME_DELTA ?? 0);
      content = `fake mp4 duration=${Number((frames / 30).toFixed(6))} frames=${frames}`;
    } else if (args.includes('-frames:v')) {
      // Fitted character clip (lib/clip.mjs fitClipArgs): exactly `-frames:v` frames at 30 fps (+ FAKE_FIT_FRAME_DELTA),
      // 1920x1080 unless FAKE_FIT_SIZE (e.g. 1280x720) says otherwise; records the setpts filter and the source name.
      const frames = Number(args[args.indexOf('-frames:v') + 1]) + Number(process.env.FAKE_FIT_FRAME_DELTA ?? 0);
      const [width, height] = (process.env.FAKE_FIT_SIZE ?? '1920x1080').split('x');
      const setpts = args[args.indexOf('-vf') + 1].split(',')[0];
      content = `fake mp4 duration=${Number((frames / 30).toFixed(6))} frames=${frames} width=${width} height=${height} fitted ${setpts} source=${path.basename(list)}`;
    } else if (args.includes('-t')) {
      // A mux copies the video (`-c:v copy`): it keeps the frame count of its first input.
      const seconds = args[args.indexOf('-t') + 1];
      let frames = Math.round(Number(seconds) * 30);
      if (args.includes('copy')) {
        frames = Number(/frames=(\d+)/.exec(readFileSync(list, 'utf8'))?.[1] ?? frames);
      }
      content = `fake mp4 duration=${seconds} frames=${frames}`;
    }
    writeFileSync(output, content);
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
  // FAKE_HF_PAGE_LINES: lines (separated by \n) the render prints on stderr, as HyperFrames forwards the page console.
  for (const line of (process.env.FAKE_HF_PAGE_LINES ?? '').split('\n').filter(Boolean)) {
    console.error(line);
  }
  await startWork();
  if (mode === 'fail') {
    console.error('Error: composition failed to load');
    process.exit(3);
  }
  if (process.env.FAKE_HF_SEEN_FILE) {
    // Which folder the render opened and what it held (T24c: generated pages render from a copy).
    const list = (folder) => {
      try {
        return readdirSync(folder).sort();
      } catch {
        return [];
      }
    };
    writeFileSync(process.env.FAKE_HF_SEEN_FILE, JSON.stringify({ dir: args[1], entries: list(args[1]), vendor: list(path.join(args[1], '_vendor')), three: list(path.join(args[1], '_vendor', 'three')), tmpdir: process.env.TMPDIR ?? null }));
  }
  if (process.env.FAKE_HF_TMP_BYTES) {
    // Fills os.tmpdir() (TMPDIR) the way a page writing browser storage would fill Chrome's profile (T24e M-C).
    writeFileSync(path.join(tmpdir(), `fake-profile-${process.pid}.bin`), Buffer.alloc(Number(process.env.FAKE_HF_TMP_BYTES)));
  }
  if (process.env.FAKE_HF_DOTDIR === '1') {
    // The real CLI leaves `.hyperframes/` in the folder it renders.
    mkdirSync(path.join(args[1], '.hyperframes'), { recursive: true });
  }
  if (mode !== 'empty') {
    const output = option('--output');
    const variablesFile = option('--variables-file');
    // A character_clip render: what the page and the fitted clip of the folder it rendered say (lib/clip.mjs).
    const fitted = path.join(args[1], 'media', '_fitted_clip.mp4');
    let clip = '';
    try {
      const page = readFileSync(path.join(args[1], option('--composition') ?? 'index.html'), 'utf8');
      clip = ` [page src ${page.includes('src="media/_fitted_clip.mp4"') ? 'fitted' : 'placeholder'}; clip ${readFileSync(fitted, 'utf8')}]`;
    } catch {
      // not a clip scene
    }
    writeFileSync(output, `fake mp4 ${variablesFile ? readFileSync(variablesFile, 'utf8') : ''}${clip}`);
  }
  console.log('@hf-progress {"code":"assemble","pct":100}');
} else if (tool === 'hyperframes' && args[0] === 'lint') {
  // `lint --json <dir>`: FAKE_LINT_JSON (the whole answer) or a clean one; records what the folder held.
  await startWork();
  const dir = args.at(-1);
  if (process.env.FAKE_LINT_SEEN_FILE) {
    const list = (folder) => {
      try {
        return readdirSync(folder).sort();
      } catch {
        return [];
      }
    };
    writeFileSync(process.env.FAKE_LINT_SEEN_FILE, JSON.stringify({ dir, vendor: list(path.join(dir, '_vendor')), three: list(path.join(dir, '_vendor', 'three')) }));
  }
  console.log(process.env.FAKE_LINT_JSON ?? JSON.stringify({ ok: true, errorCount: 0, warningCount: 0, findings: [], filesScanned: 1 }));
  process.exitCode = JSON.parse(process.env.FAKE_LINT_JSON ?? '{"errorCount":0}').errorCount > 0 ? 1 : 0;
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
  writeFileSync(path.join(output, 'seen-tmpdir.txt'), process.env.TMPDIR ?? '');
  if (process.env.FAKE_HF_TMP_BYTES) {
    writeFileSync(path.join(tmpdir(), `fake-profile-${process.pid}.bin`), Buffer.alloc(Number(process.env.FAKE_HF_TMP_BYTES)));
  }
} else if (tool === 'remotion' && args[0] === '--version') {
  console.log('4.0.548');
} else if (tool === 'remotion' && args[0] === 'render') {
  // Stand-in for bin/remotion-render.mjs: reads the job file, records it (as a `remotion-job` call, with the
  // TMPDIR it got), writes a temporary file into os.tmpdir(), prints progress lines, writes
  // `fake mp4 duration=<s> frames=<n> remotion <variables>` (frames + FAKE_REMOTION_FRAME_DELTA).
  // FAKE_REMOTION_BROWSER: `report` or `silent` starts a fake browser like Remotion does (detached: its own
  // process group, ignores SIGTERM, `--user-data-dir` below TMPDIR); `report` also prints its pid as the real
  // child does (`@remotion-browser {"pid":…}`). Its pid goes to FAKE_BROWSER_PID_FILE when set.
  const job = JSON.parse(readFileSync(option('--job'), 'utf8'));
  if (process.env.FAKE_CALLS_FILE) {
    appendFileSync(process.env.FAKE_CALLS_FILE, JSON.stringify({ tool: 'remotion-job', args: [], job, tmpdir: process.env.TMPDIR ?? null }) + '\n');
  }
  writeFileSync(path.join(tmpdir(), `remotion-fake-temp-${process.pid}`), 'temporary');
  const browserMode = process.env.FAKE_REMOTION_BROWSER;
  if (browserMode === 'report' || browserMode === 'silent') {
    const browser = spawn(process.execPath, [
      '-e', "process.on('SIGTERM', () => {}); setInterval(() => {}, 1000);",
      '--', `--user-data-dir=${path.join(tmpdir(), 'puppeteer_dev_chrome_profile-fake')}`,
    ], { detached: true, stdio: 'ignore' });
    browser.unref();
    if (process.env.FAKE_BROWSER_PID_FILE) {
      writeFileSync(process.env.FAKE_BROWSER_PID_FILE, String(browser.pid));
    }
    if (browserMode === 'report') {
      console.log(`@remotion-browser ${JSON.stringify({ pid: browser.pid })}`);
    }
  }
  console.log('remotion: bundling skipped (prebuilt)');
  console.log('@remotion-progress {"progress":0.5}');
  await startWork();
  if (mode === 'fail') {
    console.error('remotion render: Error: composition crashed');
    process.exit(1);
  }
  if (mode !== 'empty') {
    const frames = job.frames + Number(process.env.FAKE_REMOTION_FRAME_DELTA ?? 0);
    let clip = '';
    try {
      clip = ` [clip ${readFileSync(path.join(job.composition_dir, 'media', '_fitted_clip.mp4'), 'utf8').replace(/\bframes=/g, 'clip_frames=')}]`;
    } catch {
      // not a clip scene
    }
    writeFileSync(job.output, `fake mp4 duration=${Number((frames / job.fps).toFixed(6))} frames=${frames} remotion ${JSON.stringify(job.variables)}${clip}`);
  }
  console.log('@remotion-progress {"progress":1}');
} else {
  console.error(`fake-tools: unknown call ${tool} ${args.join(' ')}`);
  process.exit(64);
}
