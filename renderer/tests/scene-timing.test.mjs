import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { sceneTimeline } from '../lib/scene-timing.mjs';

describe('scene timeline (cuts in the middle of pauses, frames, fades)', () => {
  it('cuts in the middle of each pause and snaps cumulative cuts to frames', () => {
    // Scenes of 4210, 3000, 2500 ms; 300 ms between scenes, 700 ms at a section change before the third.
    const timeline = sceneTimeline({ durationsMs: [4210, 3000, 2500], pausesBeforeMs: [0, 300, 700] });
    assert.equal(timeline.narrationMs, 4210 + 300 + 3000 + 700 + 2500);
    assert.deepEqual(timeline.scenes.map((scene) => [scene.cutStartMs, scene.cutEndMs]), [[0, 4360], [4360, 7860], [7860, 10710]]);
    // F = round(cut × 30 / 1000): 0, 131 (130.8), 236 (235.8), 321 (321.3).
    assert.deepEqual(timeline.scenes.map((scene) => [scene.startFrame, scene.frames]), [[0, 131], [131, 105], [236, 85]]);
    assert.equal(timeline.totalFrames, 321);
    assert.equal(timeline.videoMs, 10700);
    assert.deepEqual(timeline.scenes.map((scene) => scene.dataDuration), ['4.366667', '3.5', '2.833333']);
  });

  it('keeps fades inside the pauses: p/2 each, 0 for the first fade in, trailing pause for the last fade out', () => {
    const timeline = sceneTimeline({ durationsMs: [2000, 2000, 2000], pausesBeforeMs: [0, 300, 700], trailingMs: 500 });
    assert.deepEqual(timeline.scenes.map((scene) => [scene.fadeInMs, scene.fadeOutMs]), [[0, 150], [150, 350], [350, 350]]);
    const noTrailing = sceneTimeline({ durationsMs: [2000, 2000], pausesBeforeMs: [0, 300] });
    assert.deepEqual(noTrailing.scenes.map((scene) => [scene.fadeInMs, scene.fadeOutMs]), [[0, 150], [150, 0]]);
    const narrow = sceneTimeline({ durationsMs: [2000, 2000], pausesBeforeMs: [0, 301], maxFadeMs: 120 });
    assert.deepEqual(narrow.scenes.map((scene) => [scene.fadeInMs, scene.fadeOutMs]), [[0, 120], [120, 0]]);
  });

  it('never accumulates rounding: the frames add up to the rounded end over many fractional scenes', () => {
    const durationsMs = Array.from({ length: 50 }, (_, index) => 1000 + ((index * 7919) % 2971) + 0.37 * index);
    const pausesBeforeMs = durationsMs.map((_, index) => (index === 0 ? 0 : index % 9 === 0 ? 700 : 300));
    const timeline = sceneTimeline({ durationsMs, pausesBeforeMs, trailingMs: 700 });
    const sum = timeline.scenes.reduce((total, scene) => total + scene.frames, 0);
    assert.equal(sum, timeline.totalFrames);
    assert.equal(timeline.totalFrames, Math.round(((timeline.narrationMs + 700) * 30) / 1000));
    for (const scene of timeline.scenes) {
      // Each cut is within half a frame of its exact time; speech never starts before its scene's first frame.
      assert.ok(Math.abs(scene.startFrame * (1000 / 30) - scene.cutStartMs) <= 1000 / 60 + 1e-9);
      assert.ok(scene.speechStartMs >= scene.cutStartMs && scene.speechEndMs <= scene.cutEndMs);
      assert.equal(Number(scene.dataDuration), Number((scene.frames / 30).toFixed(6)));
    }
  });

  it('refuses bad input', () => {
    assert.throws(() => sceneTimeline({ durationsMs: [], pausesBeforeMs: [] }), RangeError);
    assert.throws(() => sceneTimeline({ durationsMs: [1000], pausesBeforeMs: [0, 300] }), RangeError);
    assert.throws(() => sceneTimeline({ durationsMs: [0], pausesBeforeMs: [0] }), RangeError);
    assert.throws(() => sceneTimeline({ durationsMs: [1000, 1000], pausesBeforeMs: [0, -1] }), RangeError);
    assert.throws(() => sceneTimeline({ durationsMs: [1000], pausesBeforeMs: [0], fps: 29.97 }), RangeError);
    assert.throws(() => sceneTimeline({ durationsMs: [10], pausesBeforeMs: [0] }), /shorter than one frame/);
  });
});
