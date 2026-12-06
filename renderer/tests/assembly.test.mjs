import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  AAC_PEAK_MARGIN_DB, BT709_ARGS, DEFAULT_MUSIC_GAIN_DB, FILE_ONLY, audioGraph, bitrateKbps, concatList, isMp4Format,
  isProgressLine, loudnessMeasureArgs, loudnessWarnings, loudnormFilter, mixMeasureArgs, musicLoopPlan, musicUnitArgs,
  muxArgs, normalizationType, num, outputMeasureArgs, parseAssemblyRequest, parseAudioProbe, parseEbur128Summary, parseGop,
  parseLoudnormJson, parseRate, parseVideoProbe, probeAudioArgs, probeGopArgs, probeVideoArgs, progressSeconds,
  relativeMusicGainDb, videoArgs,
} from '../lib/assembly.mjs';

const base = { id: 'video-1', scenes: ['renders/v/s001.mp4', 'renders/v/s002.mp4'], narration: 'videos/v/narration.wav', output: 'renders/v/final.mp4' };
const STEREO = 'aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo';
const COMMON = ['-hide_banner', '-nostdin', '-y', '-nostats'];
const PROGRESS = ['-progress', 'pipe:1', '-stats_period', '1'];
const IN = (file) => ['-protocol_whitelist', 'file', '-i', file];

describe('assembly requests', () => {
  it('applies the defaults of the contract', () => {
    assert.deepEqual(parseAssemblyRequest(base), {
      kind: 'assembly',
      id: 'video-1',
      scenes: ['renders/v/s001.mp4', 'renders/v/s002.mp4'],
      sceneFrames: [null, null],
      narration: 'videos/v/narration.wav',
      music: null,
      output: 'renders/v/final.mp4',
      fps: 30,
      videoBitrate: '8M',
      videoBitrateKbps: 8000,
      gop: 15,
      loudness: { integrated: -14, truePeak: -1, lra: 11 },
      musicGainDb: -18,
      duck: { reductionDb: 18, attackMs: 20, releaseMs: 400 },
      musicCrossfadeMs: 2000,
      musicFadeOutMs: 3000,
    });
    assert.equal(DEFAULT_MUSIC_GAIN_DB, -18);
  });

  it('accepts every option and partial nested objects', () => {
    const request = parseAssemblyRequest({
      ...base, music: 'music/m.mp3', fps: 25, video_bitrate: '12000k', gop: 12, loudness: { integrated: -16 },
      music_gain_db: -9.5, duck: { release_ms: 250 }, music_crossfade_ms: 0, music_fade_out_ms: 1500,
    });
    assert.equal(request.music, 'music/m.mp3');
    assert.equal(request.videoBitrateKbps, 12000);
    assert.deepEqual(request.loudness, { integrated: -16, truePeak: -1, lra: 11 });
    assert.deepEqual(request.duck, { reductionDb: 18, attackMs: 20, releaseMs: 250 });
    assert.equal(request.musicCrossfadeMs, 0);
    assert.equal(request.musicGainDb, -9.5);
  });

  it('accepts frame counts per scene: {path, frames} objects (mixed with strings) or a parallel scene_frames list', () => {
    const objects = parseAssemblyRequest({ ...base, scenes: [{ path: 'renders/v/s001.mp4', frames: 127 }, 'renders/v/s002.mp4', { path: 'renders/v/s003.mp4' }] });
    assert.deepEqual(objects.scenes, ['renders/v/s001.mp4', 'renders/v/s002.mp4', 'renders/v/s003.mp4']);
    assert.deepEqual(objects.sceneFrames, [127, null, null]);
    const parallel = parseAssemblyRequest({ ...base, scene_frames: [126, 50] });
    assert.deepEqual(parallel.sceneFrames, [126, 50]);
  });

  it('normalises paths', () => {
    assert.deepEqual(parseAssemblyRequest({ ...base, scenes: ['renders//v/./s001.mp4'] }).scenes, ['renders/v/s001.mp4']);
    assert.deepEqual(parseAssemblyRequest({ ...base, scenes: [{ path: 'renders/v//s001.mp4' }] }).scenes, ['renders/v/s001.mp4']);
  });

  for (const [field, value] of [
    ['id', '../x'], ['id', ''],
    ['scenes', []], ['scenes', 'renders/v/s001.mp4'], ['scenes', Array.from({ length: 2001 }, (_, i) => `s/${i}.mp4`)],
    ['scenes', ['../outside.mp4']], ['scenes', ['/abs/s.mp4']], ['scenes', ['renders/v/s.mov']], ['scenes', ['renders/v/-s.mp4']],
    ['scenes', ['renders/v/a\nfile.mp4']], ['scenes', ['renders/.service/x/s.mp4']], ['scenes', [7]],
    ['scenes', [{ path: 'renders/v/s.mp4', frames: 0 }]], ['scenes', [{ path: 'renders/v/s.mp4', frames: 1.5 }]],
    ['scenes', [{ path: 'renders/v/s.mp4', frames: '30' }]], ['scenes', [{ path: 'renders/v/s.mp4', frames: 1_728_001 }]],
    ['scenes', [{ path: 'renders/v/s.mp4', fps: 30 }]], ['scenes', [{ frames: 30 }]], ['scenes', [{ path: '../s.mp4' }]],
    ['scenes', [[ 'renders/v/s.mp4' ]]], ['scenes', [null]],
    ['scene_frames', [30]], ['scene_frames', [30, 0]], ['scene_frames', 30], ['scene_frames', [30, '30']],
    ['narration', undefined], ['narration', 'videos/v/narration.txt'], ['narration', '../n.wav'],
    ['music', 'music/m.exe'], ['music', 'renders/.staging/m.mp3'],
    ['output', 'renders/v/final.mov'], ['output', 'renders/v/s001.mp4'], ['output', '../final.mp4'],
    ['output', 'videos/v/final.mp4'], ['output', 'final.mp4'], ['output', 'renders.mp4'],
    ['fps', 0], ['fps', 121], ['fps', 29.97], ['fps', '30'],
    ['video_bitrate', '8M; ls'], ['video_bitrate', 8], ['video_bitrate', '50k'], ['video_bitrate', '200M'],
    ['gop', 0], ['gop', 601], ['gop', 1.5],
    ['loudness', -14], ['loudness', { integrated: -4 }], ['loudness', { true_peak: 1 }], ['loudness', { lra: 0 }], ['loudness', { target: -14 }],
    ['music_gain_db', -61], ['music_gain_db', 13], ['music_gain_db', '-6'],
    ['duck', { reduction_db: 41 }], ['duck', { attack_ms: 0 }], ['duck', { release_ms: 9001 }], ['duck', { ratio: 4 }], ['duck', []],
    ['music_crossfade_ms', -1], ['music_crossfade_ms', 30_001], ['music_crossfade_ms', 0.5],
    ['music_fade_out_ms', 60_001],
    ['unexpected', 1],
  ]) {
    it(`refuses ${field}=${JSON.stringify(value)?.slice(0, 40)}`, () => {
      assert.throws(() => parseAssemblyRequest({ ...base, [field]: value }), (error) => error.status === 422);
    });
  }

  it('refuses a frame count given both ways', () => {
    assert.throws(
      () => parseAssemblyRequest({ ...base, scenes: [{ path: 'renders/v/s001.mp4', frames: 30 }, 'renders/v/s002.mp4'], scene_frames: [30, 30] }),
      (error) => error.status === 422 && /not both/.test(error.message),
    );
  });

  it('parses bitrates', () => {
    assert.equal(bitrateKbps('8M'), 8000);
    assert.equal(bitrateKbps('8.5m'), 8500);
    assert.equal(bitrateKbps('8000k'), 8000);
    assert.equal(bitrateKbps('8000000'), 8000);
  });
});

describe('assembly arguments', () => {
  const request = parseAssemblyRequest({ ...base, music: 'music/m.mp3' });
  const measured = { input_i: '-20.5', input_tp: '-4.2', input_lra: '6.1', input_thresh: '-31', target_offset: '0.1' };
  const narrationIn = (index, duration) => `[${index}:a]${STEREO},apad=whole_dur=${duration},atrim=duration=${duration},asetpts=PTS-STARTPTS`;

  it('writes the concat list with quoted absolute paths', () => {
    assert.equal(
      concatList(['/media/renders/v/s001.mp4', "/media/renders/it's/s002.mp4"]),
      "ffconcat version 1.0\nfile '/media/renders/v/s001.mp4'\nfile '/media/renders/it'\\''s/s002.mp4'\n",
    );
  });

  it('refuses resolved paths with control characters in the concat list (a symlink target with a newline, M1)', () => {
    for (const bad of ["/media/renders/a\nfile '/etc/passwd.mp4", '/media/renders/a\rb.mp4', '/media/renders/a\u0000b.mp4', '/media/x\u007f.mp4']) {
      assert.throws(() => concatList(['/media/renders/ok.mp4', bad]), (error) => error.status === 422 && error.code === 'invalid_path' && /scenes\[1\]/.test(error.message));
    }
  });

  it('encodes the video for delivery (decision 75) with BT.709 tags and no faststart on the intermediate', () => {
    assert.deepEqual(videoArgs(request, { list: '/w/scenes.ffconcat', output: '/w/video.mp4' }), [
      ...COMMON, ...PROGRESS,
      '-f', 'concat', '-safe', '0', ...IN('/w/scenes.ffconcat'),
      '-map', '0:v:0', '-an', '-sn', '-dn',
      '-c:v', 'libx264', '-preset', 'medium', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
      '-r', '30', '-fps_mode', 'cfr',
      '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-color_range', 'tv',
      '-b:v', '8000k', '-maxrate', '10000k', '-bufsize', '16000k',
      '-g', '15', '-keyint_min', '15', '-sc_threshold', '0', '-flags', '+cgop', '-bf', '2',
      '-f', 'mp4', '/w/video.mp4',
    ]);
    assert.deepEqual(BT709_ARGS.filter((_, index) => index % 2 === 1), ['bt709', 'bt709', 'bt709', 'tv']);
  });

  it('opens every input with -protocol_whitelist file (ffmpeg and ffprobe)', () => {
    const mix = { narration: '/n.wav', music: '/w/music-loop.flac', musicLooped: true, videoS: 6, musicGainDb: -28.5, narrationLufs: -20.5 };
    const calls = [
      videoArgs(request, { list: '/l', output: '/o.mp4' }), loudnessMeasureArgs('/n.wav'), musicUnitArgs('/m.mp3', { copies: 2, crossfadeS: 1, unitCopies: 3 }, '/u.flac'),
      mixMeasureArgs(request, mix), muxArgs(request, { ...mix, video: '/v.mp4', measured, output: '/o.mp4' }), outputMeasureArgs('/o.mp4'),
    ];
    for (const args of calls) {
      args.forEach((arg, index) => {
        if (arg === '-i') {
          assert.deepEqual(args.slice(index - 2, index), FILE_ONLY, `before -i ${args[index + 1]}`);
        }
      });
    }
    for (const args of [probeVideoArgs('/x.mp4'), probeAudioArgs('/x.wav'), probeGopArgs('/x.mp4', 32)]) {
      assert.deepEqual(args.slice(0, 2), FILE_ONLY);
      assert.equal(args.at(-1).startsWith('/'), true);
    }
  });

  it('builds the music (one looped input), relative gain, ducking, mix and loudness graph', () => {
    const graph = audioGraph(request, { videoS: 6, narrationInput: 1, musicInput: 2, musicGainDb: -28.5, narrationLufs: -23.5, measured: null });
    assert.deepEqual(graph.split(';'), [
      `${narrationIn(1, 6)},asplit=2[narr][key]`,
      `[2:a]${STEREO},apad=whole_dur=6,atrim=duration=6,asetpts=PTS-STARTPTS,afade=t=out:st=3:d=3,volume=-28.5dB[music]`,
      // key +3.5 dB (to -20 LUFS); threshold -20 - 18/0.95 = -38.9 dBFS.
      '[music][key]sidechaincompress=threshold=0.011288:ratio=20:attack=20:release=400:makeup=1:level_sc=1.496236:detection=rms[ducked]',
      '[narr][ducked]amix=inputs=2:duration=first:dropout_transition=0:normalize=0[mix]',
      `[mix]loudnorm=I=-14:TP=-1.5:LRA=11:print_format=json,${STEREO}[aout]`,
    ]);
  });

  it('builds the graph without music and without ducking', () => {
    const plain = parseAssemblyRequest(base);
    assert.equal(
      audioGraph(plain, { videoS: 6.5, narrationInput: 0, musicInput: null, musicGainDb: -18, narrationLufs: null, measured: null }),
      `${narrationIn(0, 6.5)}[narr];[narr]loudnorm=I=-14:TP=-1.5:LRA=11:print_format=json,${STEREO}[aout]`,
    );

    const noDuck = parseAssemblyRequest({ ...base, music: 'm.mp3', duck: { reduction_db: 0 }, music_fade_out_ms: 0 });
    const parts = audioGraph(noDuck, { videoS: 10, narrationInput: 0, musicInput: 1, musicGainDb: -18, narrationLufs: -20, measured: null }).split(';');
    assert.ok(parts.includes(`[1:a]${STEREO},apad=whole_dur=10,atrim=duration=10,asetpts=PTS-STARTPTS,volume=-18dB[music]`));
    assert.ok(parts.includes('[key]anullsink'));
    assert.ok(parts.includes('[narr][music]amix=inputs=2:duration=first:dropout_transition=0:normalize=0[mix]'));
  });

  it('clamps the fade out to the video and the key gain to the filter range', () => {
    const graph = audioGraph(request, { videoS: 2, narrationInput: 0, musicInput: 1, musicGainDb: -18, narrationLufs: -80, measured: null });
    assert.ok(graph.includes('atrim=duration=2,asetpts=PTS-STARTPTS,afade=t=out:st=0:d=2,volume=-18dB[music]'));
    assert.ok(graph.includes(':level_sc=64:'));
  });

  it('sets the music relative to the narration loudness (M5)', () => {
    assert.equal(relativeMusicGainDb(-20.5, -10, -18), -28.5);
    assert.equal(relativeMusicGainDb(-16, -30, -18), -4);
    assert.equal(relativeMusicGainDb(null, -10, -18), -18, 'unknown narration loudness → the plain gain');
    assert.equal(relativeMusicGainDb(-20, Number.NaN, -12), -12, 'silent music → the plain gain');
    assert.equal(relativeMusicGainDb(-5, -90, 12), 60, 'clamped');
  });

  it('applies measured loudness linearly (JSON output, to read the normalization type), and one pass for silence', () => {
    assert.equal(loudnormFilter(request.loudness, measured),
      'loudnorm=I=-14:TP=-1.5:LRA=11:measured_I=-20.5:measured_TP=-4.2:measured_LRA=6.1:measured_thresh=-31:offset=0.1:linear=true:print_format=json');
    assert.equal(loudnormFilter(request.loudness, { ...measured, input_i: '-inf' }), 'loudnorm=I=-14:TP=-1.5:LRA=11:print_format=json');
    assert.equal(AAC_PEAK_MARGIN_DB, 0.5);
  });

  it('measures the mix and muxes with input indexes, never paths, in the graph; one music input, looped', () => {
    const mix = { narration: '/n.wav', music: '/w/music-loop.flac', musicLooped: true, videoS: 6, musicGainDb: -28.5, narrationLufs: -23.5 };
    const measure = mixMeasureArgs(request, mix);
    assert.deepEqual(measure.slice(0, 8 + 4 + 6), [...COMMON, ...PROGRESS, ...IN('/n.wav'), '-stream_loop', '-1', ...IN('/w/music-loop.flac')]);
    assert.deepEqual(measure.slice(-5), ['-map', '[aout]', '-f', 'null', '-']);
    assert.ok(measure[measure.indexOf('-filter_complex') + 1].startsWith(`${narrationIn(0, 6)},asplit`));
    assert.equal(measure.filter((arg) => arg === '-i').length, 2);

    const mux = muxArgs(request, { ...mix, video: '/w/video.mp4', measured, output: '/w/output.mp4' });
    const graph = mux[mux.indexOf('-filter_complex') + 1];
    assert.ok(!graph.includes('/'), 'no path in the graph');
    assert.deepEqual(mux.slice(0, 8 + 8 + 6), [...COMMON, ...PROGRESS, ...IN('/w/video.mp4'), ...IN('/n.wav'), '-stream_loop', '-1', ...IN('/w/music-loop.flac')]);
    assert.deepEqual(mux.slice(mux.indexOf('-filter_complex') + 2), [
      '-map', '0:v:0', '-map', '[aout]',
      '-c:v', 'copy', '-c:a', 'aac', '-profile:a', 'aac_low', '-b:a', '384k', '-ar', '48000', '-ac', '2',
      '-t', '6', '-movflags', '+faststart',
      '-f', 'mp4', '/w/output.mp4',
    ]);
    assert.ok(graph.includes('[2:a]') && graph.includes('linear=true'));

    const unlooped = muxArgs(request, { ...mix, music: '/m.mp3', musicLooped: false, video: '/v.mp4', measured, output: '/o.mp4' });
    assert.ok(!unlooped.includes('-stream_loop'));
  });

  it('builds the music loop unit once, from one input split inside the graph (L6)', () => {
    assert.deepEqual(musicUnitArgs('/m.mp3', { copies: 2, crossfadeS: 1.5, unitCopies: 3 }, '/w/music-loop.flac'), [
      ...COMMON, ...PROGRESS, ...IN('/m.mp3'),
      '-filter_complex', `[0:a]${STEREO},asplit=3[m0][m1][m2];[m0][m1]acrossfade=d=1.5:c1=qsin:c2=qsin[x1];[x1][m2]acrossfade=d=1.5:c1=qsin:c2=qsin[unit]`,
      '-map', '[unit]', '-c:a', 'flac', '-f', 'flac', '/w/music-loop.flac',
    ]);
    const cut = musicUnitArgs('/m.mp3', { copies: 2, crossfadeS: 0, unitCopies: 3 }, '/u.flac');
    assert.equal(cut[cut.indexOf('-filter_complex') + 1], `[0:a]${STEREO},asplit=3[m0][m1][m2];[m0][m1]concat=n=2:v=0:a=1[x1];[x1][m2]concat=n=2:v=0:a=1[unit]`);
  });

  it('measures one file and the delivered file', () => {
    assert.deepEqual(loudnessMeasureArgs('/n.wav'), [...COMMON, ...IN('/n.wav'), '-map', '0:a:0', '-af', 'loudnorm=print_format=json', '-f', 'null', '-']);
    assert.deepEqual(outputMeasureArgs('/o.mp4'), [...COMMON, ...PROGRESS, ...IN('/o.mp4'), '-map', '0:a:0', '-af', 'ebur128=peak=true:framelog=quiet', '-f', 'null', '-']);
    assert.deepEqual(probeGopArgs('/o.mp4', 32), [...FILE_ONLY, '-v', 'error', '-select_streams', 'v:0', '-read_intervals', '%+#32', '-show_entries', 'packet=flags', '-of', 'csv=p=0', '/o.mp4']);
    assert.ok(probeVideoArgs('/o.mp4').includes('stream=codec_name,profile,width,height,r_frame_rate,pix_fmt,nb_frames:format=format_name,duration'));
  });

  it('plans the music loops so the crossfaded copies cover the video, with one spare copy in the unit (L5)', () => {
    assert.deepEqual(musicLoopPlan(150, 100, 2), { copies: 1, crossfadeS: 0, unitCopies: 1 });
    assert.deepEqual(musicLoopPlan(4, 6, 2), { copies: 2, crossfadeS: 2, unitCopies: 3 });
    assert.deepEqual(musicLoopPlan(150, 1800, 2), { copies: 13, crossfadeS: 2, unitCopies: 14 });
    assert.deepEqual(musicLoopPlan(3, 10, 2), { copies: 6, crossfadeS: 1.5, unitCopies: 7 });
    assert.deepEqual(musicLoopPlan(1, 1000, 0), { copies: 1000, crossfadeS: 0, unitCopies: 1000 }, 'the spare never passes the cap');
    for (const [musicS, videoS, crossfadeS] of [[150, 1800, 2], [3, 10, 2], [4, 6, 2], [7.3, 61.1, 0]]) {
      const plan = musicLoopPlan(musicS, videoS, crossfadeS);
      assert.ok(plan.copies * musicS - (plan.copies - 1) * plan.crossfadeS >= videoS);
    }
    assert.throws(() => musicLoopPlan(0.5, 10, 2), (error) => error.status === 422 && error.code === 'music_too_short' && /too short/.test(error.message));
    assert.throws(() => musicLoopPlan(1, 14_400, 0), (error) => error.code === 'music_too_short' && /1000/.test(error.message));
  });

  it('formats numbers for filter graphs without exponents', () => {
    assert.equal(num(6), '6');
    assert.equal(num(0.0000001), '0');
    assert.equal(num(-0.0000001), '0');
    assert.equal(num(-38.94736842), '-38.947368');
    assert.throws(() => num(Number.NaN));
    assert.throws(() => num(1e21));
  });
});

describe('FFmpeg output parsing', () => {
  it('reads progress lines', () => {
    assert.equal(progressSeconds('out_time_us=1500000'), 1.5);
    assert.equal(progressSeconds('out_time_ms=2000000'), 2);
    assert.equal(progressSeconds('out_time_us=N/A'), null);
    assert.equal(progressSeconds('frame=12'), null);
    assert.ok(isProgressLine('progress=continue'));
    assert.ok(isProgressLine('bitrate=N/A'));
    assert.ok(!isProgressLine('[aac @ 0x1] Too many bits'));
  });

  it('reads the loudnorm JSON block (the last one)', () => {
    const lines = [
      '[Parsed_loudnorm_0 @ 0xaaa] ', '{', '\t"input_i" : "-30.00",', '\t"input_tp" : "-9.00"', '}',
      'noise', '[Parsed_loudnorm_1 @ 0xbbb] ', '{', '\t"input_i" : "-20.10",', '\t"input_tp" : "-3.25"', '}',
    ];
    assert.deepEqual(parseLoudnormJson(lines), { input_i: '-20.10', input_tp: '-3.25' });
    assert.equal(parseLoudnormJson(['no block']), null);
    assert.equal(parseLoudnormJson(['[Parsed_loudnorm_0 @ 0x1] ', '{', 'broken', '}']), null);
    assert.equal(parseLoudnormJson(['[Parsed_loudnorm_0 @ 0x1] ', '{', '\t"input_i" : "-20.10",']), null, 'unterminated');
  });

  it('reads the loudnorm block with progress and log lines mixed in', () => {
    const lines = [
      'out_time_us=1000000', '[Parsed_loudnorm_0 @ 0xaaa] ', 'progress=continue', '{', '\t"input_i" : "-21.40",',
      'out_time_us=2000000', '[aac @ 0x1] Qavg: 1234', '\t"input_tp" : "-3.10",', 'bitrate=N/A',
      '\t"normalization_type" : "linear",', '\t"target_offset" : "0.20"', 'progress=end', '}',
    ];
    assert.deepEqual(parseLoudnormJson(lines), { input_i: '-21.40', input_tp: '-3.10', normalization_type: 'linear', target_offset: '0.20' });
  });

  it('reads the normalization type and builds loudness warnings (M6)', () => {
    assert.equal(normalizationType({ normalization_type: 'linear' }), 'linear');
    assert.equal(normalizationType({ normalization_type: ' Dynamic ' }), 'dynamic');
    assert.equal(normalizationType({ normalization_type: 'other' }), null);
    assert.equal(normalizationType(null), null);

    const target = { integrated: -14, truePeak: -1 };
    assert.deepEqual(loudnessWarnings({ integrated: -14.6, true_peak: -1.2 }, target), []);
    assert.deepEqual(loudnessWarnings({ integrated: -15.2, true_peak: -0.4 }, target).map((warning) => warning.code),
      ['loudness_off_target', 'true_peak_over']);
    assert.deepEqual(loudnessWarnings({ integrated: -12.9, true_peak: -1 }, target).map((warning) => warning.code), ['loudness_off_target']);
    assert.deepEqual(loudnessWarnings({ integrated: -13, true_peak: -1 }, target), [], 'exactly 1 LU off and exactly at the ceiling pass');
    assert.deepEqual(loudnessWarnings({ integrated: null, true_peak: null }, target).map((warning) => warning.code), ['loudness_unmeasured']);
    assert.match(loudnessWarnings({ integrated: -15.2, true_peak: -2 }, target)[0].message, /-15\.2 LUFS .* -14 LUFS/);
  });

  it('reads the ebur128 summary (the last one), ignoring progress lines', () => {
    const lines = [
      '[Parsed_ebur128_0 @ 0xaaab] Summary:', '', '  Integrated loudness:', '    I:         -14.0 LUFS', '    Threshold: -24.6 LUFS', '',
      '  Loudness range:', '    LRA:         5.3 LU', '    Threshold: -34.6 LUFS', '', '  True peak:', '    Peak:       -1.2 dBFS',
    ];
    assert.deepEqual(parseEbur128Summary(lines), { integrated: -14, true_peak: -1.2, lra: 5.3 });
    const mixed = ['out_time_us=1', '[Parsed_ebur128_0 @ 0x1] Summary:', 'I=5', '    I:         -30.0 LUFS', 'progress=continue',
      '[Parsed_ebur128_0 @ 0x2] Summary:', 'out_time_us=6000000', '    I:         -14.2 LUFS', 'progress=end', '    LRA:         4.0 LU', 'total_size=10', '    Peak:       -1.6 dBFS'];
    assert.deepEqual(parseEbur128Summary(mixed), { integrated: -14.2, true_peak: -1.6, lra: 4 });
    assert.deepEqual(parseEbur128Summary(['[Parsed_ebur128_0 @ 0x1] Summary:', '    I:         -inf LUFS']), { integrated: null, true_peak: null, lra: null });
    assert.deepEqual(parseEbur128Summary([]), { integrated: null, true_peak: null, lra: null });
  });

  it('reads probes (format, frame count), rates and the GOP', () => {
    assert.equal(parseRate('30/1'), 30);
    assert.equal(parseRate('30000/1001'), 29.97);
    assert.equal(parseRate('0/0'), null);
    assert.equal(parseRate('x'), null);
    assert.deepEqual(parseVideoProbe(JSON.stringify({
      streams: [{ codec_name: 'h264', profile: 'High', width: 1920, height: 1080, r_frame_rate: '30/1', pix_fmt: 'yuv420p', nb_frames: '127' }],
      format: { format_name: 'mov,mp4,m4a,3gp,3g2,mj2', duration: '4.233333' },
    })), {
      formatName: 'mov,mp4,m4a,3gp,3g2,mj2', codec: 'h264', profile: 'High', width: 1920, height: 1080, rate: '30/1', fps: 30, pixFmt: 'yuv420p', frames: 127, durationS: 4.233333,
    });
    assert.equal(parseVideoProbe(JSON.stringify({ streams: [{ width: 2, height: 2, nb_frames: 'N/A' }], format: {} })).frames, null);
    assert.equal(parseVideoProbe('{"streams":[]}'), null);
    assert.equal(parseVideoProbe('not json'), null);
    assert.ok(isMp4Format('mov,mp4,m4a,3gp,3g2,mj2'));
    assert.ok(!isMp4Format('matroska,webm'));
    assert.ok(!isMp4Format('mp4x'));
    assert.ok(!isMp4Format(null));
    assert.deepEqual(parseAudioProbe('{"streams":[{"codec_type":"audio"}],"format":{"duration":"6.5"}}'), { durationS: 6.5 });
    assert.equal(parseAudioProbe('{"streams":[],"format":{}}'), null);
    assert.equal(parseGop(['K__', ...Array(14).fill('___'), 'K__', '___'].join('\n')), 15);
    assert.equal(parseGop('K__\n___\n'), null);
  });
});
