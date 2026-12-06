import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { BT709_ARGS } from '../lib/assembly.mjs';
import { CLIP_PLACEHOLDER, clipVariables, fitClipArgs, withFittedSource } from '../lib/clip.mjs';
import { compositionIdOf, framesForDuration } from '../lib/composition.mjs';
import { countFramesArgs, countPacketsArgs, isClipFormat, mediaProbeArgs, parseCountedFrames, parseMediaProbe, parseProbeRequest, publicProbe, rational } from '../lib/probe.mjs';
import { framesToSeconds } from '../lib/templates.mjs';
import { FITTED_CLIP, HOLD_ZOOM, MIN_CLIP_SPEED, clipFit } from '../remotion/src/clip-fit.js';

describe('clip fitting maths (clipFit)', () => {
  it('slows down a clip up to 1.25× shorter than the scene so it lasts exactly the scene', () => {
    // 4 s at 25 fps into 4.5 s: rate 0.889, played at 0.889×.
    const fit = clipFit({ clipFrames: 100, clipFps: 25, sceneS: 4.5 });
    assert.equal(fit.mode, 'slow');
    assert.ok(Math.abs(fit.rate - 4 / 4.5) < 1e-12);
    assert.equal(fit.speed, fit.rate);
    assert.equal(fit.playedS, 4.5);
    assert.equal(fit.holdStartS, null);
    // Exactly 1.25× shorter (4 s into 5 s) is still a slowdown at 0.8×, no hold.
    const edge = clipFit({ clipFrames: 100, clipFps: 25, sceneS: 5 });
    assert.deepEqual([edge.mode, edge.speed, edge.holdStartS], ['slow', 0.8, null]);
  });

  it('never speeds up: a longer clip plays at 1× and is cut at the scene end', () => {
    const fit = clipFit({ clipFrames: 100, clipFps: 25, sceneS: 3 });
    assert.deepEqual([fit.mode, fit.speed, fit.playedS, fit.holdStartS], ['trim', 1, 3, null]);
    assert.ok(Math.abs(fit.rate - 4 / 3) < 1e-12);
    const equal = clipFit({ clipFrames: 120, clipFps: 30, sceneS: 4 });
    assert.deepEqual([equal.mode, equal.speed], ['trim', 1]);
  });

  it('a clip more than 1.25× shorter plays at 0.8× and holds its last frame for the rest (zoom 1 → 1.04)', () => {
    // 4 s at 25 fps into 6 s: played for 5 s at 0.8×, held for 1 s; into 9 s: held for 4 s.
    for (const [sceneS, hold] of [[6, 1], [9, 4]]) {
      const fit = clipFit({ clipFrames: 100, clipFps: 25, sceneS });
      assert.equal(fit.mode, 'hold');
      assert.equal(fit.speed, MIN_CLIP_SPEED);
      assert.ok(Math.abs(fit.playedS - 5) < 1e-12);
      assert.equal(fit.holdStartS, fit.playedS);
      assert.ok(Math.abs(sceneS - fit.holdStartS - hold) < 1e-12);
    }
    assert.equal(HOLD_ZOOM, 1.04);
  });

  it('handles frame rates that are not whole numbers (29.97, 23.976)', () => {
    const fit = clipFit({ clipFrames: 240, clipFps: 24000 / 1001, sceneS: 11 });
    assert.equal(fit.mode, 'slow');
    assert.ok(Math.abs(fit.clipS - 10.01) < 1e-9);
    assert.ok(Math.abs(fit.speed - 10.01 / 11) < 1e-9);
    assert.equal(clipFit({ clipFrames: 240, clipFps: 24000 / 1001, sceneS: 10.01 }).mode, 'trim');
  });

  it('answers null for inputs that are not positive finite numbers', () => {
    for (const input of [
      { clipFrames: 0, clipFps: 25, sceneS: 4 }, { clipFrames: 100, clipFps: 0, sceneS: 4 }, { clipFrames: 100, clipFps: 25, sceneS: 0 },
      { clipFrames: Number.NaN, clipFps: 25, sceneS: 4 }, { clipFrames: '100', clipFps: 25, sceneS: 4 }, { clipFrames: 100, clipFps: Infinity, sceneS: 4 }, {},
    ]) {
      assert.equal(clipFit(input), null, JSON.stringify(input));
    }
  });
});

describe('fitted clip FFmpeg arguments (fitClipArgs)', () => {
  it('builds an argument array: whitelisted formats, probed stream, slowdown, scene fps, square pixels, cover crop to 1920×1080 in BT.709, held last frame, exact frames, no audio', () => {
    const args = fitClipArgs('/media/scenes/s1/media/clip.mov', '/media/renders/.service/j/work/composition/media/_fitted_clip.mp4.partial.mp4', { speed: 0.8, frames: 270, fps: 30, streamIndex: 1 });
    assert.deepEqual(args.slice(args.indexOf('-protocol_whitelist'), args.indexOf('-i') + 2), [
      '-protocol_whitelist', 'file', '-format_whitelist', 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm', '-i', '/media/scenes/s1/media/clip.mov',
    ]);
    assert.equal(args[args.indexOf('-vf') + 1], [
      'setpts=(PTS-STARTPTS)/0.8',
      'fps=30',
      'scale=iw*sar:ih',
      'scale=1920:1080:force_original_aspect_ratio=increase:flags=lanczos:in_color_matrix=auto:out_color_matrix=bt709:out_range=tv',
      'crop=1920:1080',
      'setsar=1',
      'tpad=stop_mode=clone:stop_duration=10',
      'format=yuv420p',
    ].join(','));
    assert.equal(args[args.indexOf('-frames:v') + 1], '270');
    for (const flag of ['-an', '-sn', '-dn']) {
      assert.ok(args.includes(flag), flag);
    }
    assert.deepEqual(args.slice(args.indexOf('-map'), args.indexOf('-map') + 2), ['-map', '0:1'], 'the probed video stream, not "the first video"');
    assert.ok(!args.includes('0:v:0'));
    assert.ok(BT709_ARGS.every((value) => args.includes(value)));
    assert.equal(args.at(-1), '/media/renders/.service/j/work/composition/media/_fitted_clip.mp4.partial.mp4');
    assert.ok(args.every((arg) => typeof arg === 'string'), 'strings only (spawn without a shell)');
  });

  it('plays at 1× with a plain pts reset, and writes slow speeds with at most 6 decimals', () => {
    assert.match(fitClipArgs('/a.mp4', '/b.mp4', { speed: 1, frames: 90, fps: 30, streamIndex: 0 }).join(' '), / -vf setpts=PTS-STARTPTS,fps=30,/);
    assert.match(fitClipArgs('/a.mp4', '/b.mp4', { speed: 4 / 4.5, frames: 135, fps: 30, streamIndex: 0 }).join(' '), /setpts=\(PTS-STARTPTS\)\/0\.888889,/);
  });

  it('refuses values that are not a speed in (0, 1], whole positive frames and fps, or a stream index', () => {
    for (const plan of [
      { speed: 1.2, frames: 1, fps: 30, streamIndex: 0 }, { speed: 0, frames: 1, fps: 30, streamIndex: 0 }, { speed: 1, frames: 0, fps: 30, streamIndex: 0 },
      { speed: 1, frames: 2.5, fps: 30, streamIndex: 0 }, { speed: 1, frames: 1, fps: 29.97, streamIndex: 0 },
      { speed: 1, frames: 1, fps: 30 }, { speed: 1, frames: 1, fps: 30, streamIndex: -1 }, { speed: 1, frames: 1, fps: 30, streamIndex: '1' },
    ]) {
      assert.throws(() => fitClipArgs('/a', '/b', plan), RangeError, JSON.stringify(plan));
    }
  });
});

describe('character_clip variables and page', () => {
  it('accepts a media path, whole clip_frames and a clip_fps', () => {
    assert.deepEqual(clipVariables({ clip: ' media/clip.mov ', clip_frames: 100, clip_fps: 25 }), { clip: 'media/clip.mov', clipFrames: 100, clipFps: 25 });
    assert.equal(clipVariables({ clip: 'media/c/clip.webm', clip_frames: 1, clip_fps: 29.97 }).clipFps, 29.97);
  });

  for (const [label, variables] of [
    ['no variables', null],
    ['no clip', { clip_frames: 100, clip_fps: 25 }],
    ['clip outside media/', { clip: 'clip.mp4', clip_frames: 100, clip_fps: 25 }],
    ['clip with ..', { clip: 'media/../x.mp4', clip_frames: 100, clip_fps: 25 }],
    ['clip as URL', { clip: 'https://e.com/c.mp4', clip_frames: 100, clip_fps: 25 }],
    ['the fitted clip itself', { clip: FITTED_CLIP, clip_frames: 100, clip_fps: 25 }],
    ['clip_frames missing', { clip: 'media/clip.mp4', clip_fps: 25 }],
    ['clip_frames 0', { clip: 'media/clip.mp4', clip_frames: 0, clip_fps: 25 }],
    ['clip_frames fractional', { clip: 'media/clip.mp4', clip_frames: 99.5, clip_fps: 25 }],
    ['clip_frames as text', { clip: 'media/clip.mp4', clip_frames: '100', clip_fps: 25 }],
    ['clip_fps 0', { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 0 }],
    ['clip_fps as text (a JSON number is required)', { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: '25' }],
    ['clip_fps missing', { clip: 'media/clip.mp4', clip_frames: 100 }],
    ['clip_frames as a float with a zero fraction text', { clip: 'media/clip.mp4', clip_frames: '100.0', clip_fps: 25 }],
    ['clip_fps 241', { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 241 }],
  ]) {
    it(`refuses ${label} with 422 invalid_value`, () => {
      assert.throws(() => clipVariables(variables), (error) => error.status === 422 && error.code === 'invalid_value');
    });
  }

  it('writes the fitted clip over the one placeholder of the page, refusing pages without exactly one', () => {
    const page = `<div id="root" data-composition-id="character_clip"><video id="clip" src="${CLIP_PLACEHOLDER}"></video></div>`;
    assert.equal(withFittedSource(page), '<div id="root" data-composition-id="character_clip"><video id="clip" src="media/_fitted_clip.mp4"></video></div>');
    for (const bad of ['<video src="media/clip.mp4"></video>', page + page]) {
      assert.throws(() => withFittedSource(bad), (error) => error.code === 'invalid_template');
    }
  });

  it('reads the composition id of a page and the frames HyperFrames renders for its data-duration', () => {
    assert.equal(compositionIdOf('<!-- <div data-composition-id="x"> --><div id="root" data-composition-id="character_clip" data-duration="6">'), 'character_clip');
    assert.equal(compositionIdOf('<div id="root">'), null);
    for (const frames of [1, 50, 127, 135, 180, 270, 54_000]) {
      assert.equal(framesForDuration(Number(framesToSeconds(frames, 30)), 30), frames);
    }
    // README "Frames": a length that is not a whole number of frames is rounded up, float noise is not.
    assert.equal(framesForDuration(4.21, 30), 127);
    assert.equal(framesForDuration(4.2, 30), 126);
    assert.equal(framesForDuration(1.6668, 30), 51);
  });
});

describe('media probe parsing', () => {
  const answer = (video = {}, extra = [], format = {}) => JSON.stringify({
    streams: [
      { index: 0, codec_type: 'video', codec_name: 'h264', width: 1280, height: 720, avg_frame_rate: '25/1', r_frame_rate: '25/1', pix_fmt: 'yuv420p', nb_frames: '100', duration: '4.000000', disposition: { attached_pic: 0 }, ...video },
      ...extra,
    ],
    format: { duration: '4.040000', format_name: 'mov,mp4,m4a,3gp,3g2,mj2', ...format },
  });

  it('reads the first video stream: index, container, codec, size, pixel format, rate, frames, duration, audio', () => {
    const probe = parseMediaProbe(answer({}, [{ index: 1, codec_type: 'audio', codec_name: 'aac' }]));
    assert.deepEqual(probe, { streamIndex: 0, formatName: 'mov,mp4,m4a,3gp,3g2,mj2', codec: 'h264', width: 1280, height: 720, pixFmt: 'yuv420p', fps: 25, fpsExact: 25, frames: 100, durationS: 4, hasAudio: true });
    assert.deepEqual(publicProbe(probe), { duration_ms: 4000, frames: 100, fps: 25, width: 1280, height: 720, codec: 'h264', pix_fmt: 'yuv420p', has_audio: true });
    assert.equal(parseMediaProbe(answer()).hasAudio, false);
  });

  it('keeps the index of the video stream when an attached picture comes first (T18g L1)', () => {
    const cover = { index: 0, codec_type: 'video', codec_name: 'mjpeg', width: 600, height: 600, avg_frame_rate: '0/0', r_frame_rate: '90000/1', disposition: { attached_pic: 1 } };
    const probe = parseMediaProbe(JSON.stringify({
      streams: [cover, { index: 1, codec_type: 'video', codec_name: 'h264', width: 1280, height: 720, avg_frame_rate: '25/1', nb_frames: '100', disposition: { attached_pic: 0 } }, { index: 2, codec_type: 'audio' }],
      format: { format_name: 'mov,mp4,m4a,3gp,3g2,mj2', duration: '4.0' },
    }));
    assert.deepEqual([probe.streamIndex, probe.width, probe.codec], [1, 1280, 'h264']);
    assert.equal(parseMediaProbe(answer({ index: undefined })), null, 'a stream without an index cannot be mapped');
  });

  it('prefers avg_frame_rate, keeps the exact ratio, and falls back to r_frame_rate', () => {
    const ntsc = parseMediaProbe(answer({ avg_frame_rate: '30000/1001', r_frame_rate: '60/1' }));
    assert.equal(ntsc.fps, 29.97);
    assert.equal(ntsc.fpsExact, 30000 / 1001);
    assert.equal(parseMediaProbe(answer({ avg_frame_rate: '0/0', r_frame_rate: '24/1' })).fps, 24);
    assert.equal(parseMediaProbe(answer({ avg_frame_rate: '0/0', r_frame_rate: '0/0' })), null);
  });

  it('leaves frames null when the container has no count (counted later), and the duration from the container', () => {
    const webm = parseMediaProbe(answer({ nb_frames: undefined, duration: undefined, codec_name: 'vp9' }));
    assert.equal(webm.frames, null);
    assert.equal(webm.durationS, 4.04);
    assert.equal(publicProbe({ ...webm, frames: 101, durationS: null }).duration_ms, 4040);
    assert.equal(parseCountedFrames('{"streams":[{"nb_read_frames":"101"}]}'), 101);
    assert.equal(parseCountedFrames('{"streams":[{"nb_read_packets":"101"}]}', 'nb_read_packets'), 101);
    assert.equal(parseCountedFrames('{"streams":[{"nb_read_packets":"101"}]}'), null, 'the field asked for');
    for (const bad of ['{"streams":[{"nb_read_frames":"0"}]}', '{"streams":[]}', 'nope']) {
      assert.equal(parseCountedFrames(bad), null, bad);
    }
  });

  it('finds no video in audio-only files, cover pictures or unreadable output', () => {
    assert.equal(parseMediaProbe(JSON.stringify({ streams: [{ codec_type: 'audio' }], format: {} })), null);
    assert.equal(parseMediaProbe(answer({ disposition: { attached_pic: 1 } })), null, 'an MP3 cover is not video');
    assert.equal(parseMediaProbe(answer({ width: 0 })), null);
    assert.equal(parseMediaProbe('not json'), null);
    assert.deepEqual([rational('25/1'), rational('30000/1001'), rational('0/0'), rational('x'), rational(null)], [{ num: 25, den: 1 }, { num: 30000, den: 1001 }, null, null, null]);
  });

  it('accepts only the containers of a clip: MP4/MOV family and Matroska/WebM (T18g M1)', () => {
    for (const name of ['mov,mp4,m4a,3gp,3g2,mj2', 'matroska,webm', 'mp4', 'webm']) {
      assert.equal(isClipFormat(name), true, name);
    }
    for (const name of ['hls,applehttp', 'concat', 'mpegts', 'avi', 'image2', 'lavfi', '', null, undefined]) {
      assert.equal(isClipFormat(name), false, String(name));
    }
    assert.ok(parseMediaProbe(answer({}, [], { format_name: 'hls,applehttp' })).formatName.startsWith('hls'));
  });

  it('probes with argument arrays, local files and the clip containers only', () => {
    const all = [mediaProbeArgs('/m/a.mp4'), countPacketsArgs('/m/a.mp4', 1), countFramesArgs('/m/a.mp4', 1)];
    for (const args of all) {
      assert.deepEqual(args.slice(0, 4), ['-protocol_whitelist', 'file', '-format_whitelist', 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm']);
      assert.equal(args.at(-1), '/m/a.mp4');
    }
    assert.deepEqual(all[1].slice(all[1].indexOf('-select_streams'), all[1].indexOf('-select_streams') + 4), ['-select_streams', '1', '-count_packets', '-show_entries']);
    assert.ok(all[1].includes('stream=nb_read_packets') && !all[1].includes('-count_frames'), 'packets are counted without decoding');
    assert.ok(all[2].includes('-count_frames') && all[2].includes('stream=nb_read_frames'));
    assert.equal(all[2][all[2].indexOf('-select_streams') + 1], '1', 'the probed stream, not v:0');
    assert.ok(mediaProbeArgs('/m/a.mp4').some((arg) => arg.includes('format_name')));
    for (const bad of [undefined, -1, 1.5, 'v:0']) {
      assert.throws(() => countFramesArgs('/m/a.mp4', bad), RangeError, String(bad));
      assert.throws(() => countPacketsArgs('/m/a.mp4', bad), RangeError, String(bad));
    }
  });

  it('parses the POST /probe body: {path} only, relative and confined', () => {
    assert.deepEqual(parseProbeRequest({ path: 'characters/c1/clips/./a.mp4' }), { path: 'characters/c1/clips/a.mp4' });
    for (const [body, code] of [[{}, 'invalid_path'], [{ path: '' }, 'invalid_path'], [{ path: '../x.mp4' }, 'path_escape'], [{ path: '/etc/passwd' }, 'path_escape'],
      [{ path: 'renders/.service/x/status.json' }, 'path_escape'], [{ path: 'a/-x.mp4' }, 'invalid_path'], [{ path: 'a.mp4', extra: 1 }, 'unknown_field']]) {
      assert.throws(() => parseProbeRequest(body), (error) => error.status === 422 && error.code === code, JSON.stringify(body));
    }
  });
});
