// One-off generator of the golden fixture scene-timeline.json (T14f): the JS reference `sceneTimeline()` of
// renderer/lib/scene-timing.mjs on a few inputs, so tests/Unit/Render/SceneTimelineTest.php can check that the PHP
// port (ScenePlanner::timeline) gives the same cuts, frames, fades and data-duration values.
//
// Run from the repository root; the renderer image mounts ./renderer at /srv/renderer and the script is read from
// stdin, so nothing outside renderer/ needs to be mounted:
//   docker compose run --rm --no-deps -T renderer node --input-type=module \
//     < tests/Fixtures/render/generate-scene-timeline.mjs > tests/Fixtures/render/scene-timeline.json
import { sceneTimeline } from '/srv/renderer/lib/scene-timing.mjs';

const fifty = Array.from({ length: 50 }, (_, index) => 1013 + ((index * 7919) % 9973));
const fiftyPauses = fifty.map((_, index) => (index === 0 ? 0 : [300, 700, 333, 0, 5000, 1, 299][index % 7]));

const cases = [
  { name: 'odd pauses, 1 s tail', durationsMs: [4210, 3001, 2500, 1777], pausesBeforeMs: [0, 301, 701, 333], trailingMs: 1000 },
  { name: '0 ms pauses, 1 s tail', durationsMs: [1000, 1500, 999, 2001], pausesBeforeMs: [0, 0, 0, 0], trailingMs: 1000 },
  { name: 'example pauses, 1 s tail', durationsMs: [500, 500, 500, 500, 500, 500], pausesBeforeMs: [0, 700, 300, 700, 300, 700], trailingMs: 1000 },
  { name: 'single scene, 1 s tail', durationsMs: [4210], pausesBeforeMs: [0], trailingMs: 1000 },
  { name: 'odd pauses, no tail', durationsMs: [1234, 4321, 999], pausesBeforeMs: [0, 333, 1], trailingMs: 0 },
  { name: 'long pauses, narrow fades', durationsMs: [2000, 2000, 2000], pausesBeforeMs: [0, 5000, 301], trailingMs: 1000, maxFadeMs: 120 },
  { name: '50 scenes, mixed pauses, 1 s tail', durationsMs: fifty, pausesBeforeMs: fiftyPauses, trailingMs: 1000 },
];

const output = {
  generated_by: 'tests/Fixtures/render/generate-scene-timeline.mjs (sceneTimeline of renderer/lib/scene-timing.mjs)',
  fps: 30,
  cases: cases.map((input) => {
    const maxFadeMs = input.maxFadeMs ?? 350;
    const timeline = sceneTimeline({ ...input, fps: 30, maxFadeMs });

    return { name: input.name, input: { ...input, fps: 30, maxFadeMs }, output: timeline };
  }),
};

process.stdout.write(`${JSON.stringify(output, null, 1)}\n`);
