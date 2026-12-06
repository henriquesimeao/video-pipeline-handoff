import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { describe, it } from 'node:test';
import { common } from '../remotion/src/kit.js';
import { HOLD_ZOOM, clipFit } from '../remotion/src/clip-fit.js';
import { SCENES } from '../remotion/src/scenes.js';
import { CSS_TEMPLATE_KEYS, generateTemplatesCss, scopeTemplateCss, styleBlocks } from '../remotion/templates-css.mjs';
import { SHARED_DIR, TEMPLATES_ROOT, TEMPLATE_KEYS, framesToSeconds } from '../lib/templates.mjs';
import { REMOTION_TEMPLATES } from '../lib/args.mjs';
import { RENDERER_ROOT } from './support/helpers.mjs';

/**
 * T16d M3: the Remotion templates are checked against the HTML templates themselves, not against a copy.
 *
 * - Tweens: each template's inline script (templates/hyperframes/<key>/landscape/index.html) runs in `vm` with the
 *   real `_shared/scene.js` (SceneKit), a minimal DOM and a GSAP stub that records every `fromTo`/`to`; the
 *   Remotion side records `SCENES[key](variables)` on the same stub. Both lists must be equal, in order:
 *   target, method, from props, to props (duration and ease included), position.
 * - CSS: `remotion/src/templates.css` must be exactly what `remotion/templates-css.mjs` generates from the HTML
 *   `<style>` blocks.
 */

const FPS = 30;

/** Element ids declared in an HTML document. */
function idsOf(html) {
  return [...html.matchAll(/\sid="([^"]+)"/g)].map((match) => match[1]);
}

function inlineScripts(html) {
  return [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]);
}

/** Minimal DOM for the template scripts: elements by id, the composition root with its data-duration. */
function fakeDocument(html, key, durationText) {
  const elements = new Map();
  for (const id of idsOf(html)) {
    const classes = new Set();
    const attributes = new Map();
    elements.set(id, {
      id,
      textContent: '',
      style: { setProperty() {} },
      classList: { add: (name) => classes.add(name), remove: (name) => classes.delete(name), contains: (name) => classes.has(name) },
      getAttribute: (name) => (attributes.has(name) ? attributes.get(name) : null),
      setAttribute: (name, value) => attributes.set(name, String(value)),
    });
  }
  const root = elements.get('root');
  root.setAttribute('data-composition-id', key);
  root.setAttribute('data-width', '1920');
  root.setAttribute('data-height', '1080');
  root.setAttribute('data-duration', durationText);

  return {
    getElementById: (id) => elements.get(id) ?? null,
    querySelector: (selector) => (selector === '[data-composition-id]' ? root : null),
  };
}

/** Records tweens as plain data; `target` is the element id for `'#id'` strings and elements alike. */
function recorder() {
  const tweens = [];
  const sets = [];
  const id = (target) => (typeof target === 'string' ? target.replace(/^#/, '') : target.id);
  const copy = (value) => JSON.parse(JSON.stringify(value));
  const tl = {
    fromTo(target, from, to, position) {
      tweens.push({ method: 'fromTo', target: id(target), from: copy(from), to: copy(to), position });
      return tl;
    },
    to(target, to, position) {
      tweens.push({ method: 'to', target: id(target), from: null, to: copy(to), position });
      return tl;
    },
    set(target, vars, position) {
      sets.push(position);
      return tl;
    },
  };

  return { tl, tweens, sets };
}

let sceneKitSource;

/** Tweens the HTML template adds for these variables and frames. */
async function htmlTweens(key, variables, frames) {
  sceneKitSource ??= await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8');
  const html = await readFile(path.join(TEMPLATES_ROOT, key, 'landscape', 'index.html'), 'utf8');
  const record = recorder();
  const window = { __hyperframes: { getVariables: () => JSON.parse(JSON.stringify(variables)) } };
  const context = vm.createContext({
    window,
    document: fakeDocument(html, key, framesToSeconds(frames, FPS)),
    gsap: { timeline: () => record.tl },
    Intl,
  });
  vm.runInContext(sceneKitSource, context);
  const scripts = inlineScripts(html);
  assert.equal(scripts.length, 1, `${key}: one inline script`);
  vm.runInContext(scripts[0], context);
  assert.equal(window.__timelines[key], record.tl, `${key} registers its timeline`);

  return { ...record, duration: Number(framesToSeconds(frames, FPS)) };
}

/** Tweens the Remotion template adds for the same variables and frames. */
function remotionTweens(key, variables, frames) {
  const record = recorder();
  SCENES[key](variables)(record.tl, common(variables, frames, FPS));

  return record;
}

/** Deep equality where numbers may differ by `epsilon` (the HTML reads the 6-decimal data-duration, Remotion frames / fps). */
function assertClose(actual, expected, where, epsilon = 1e-5) {
  if (typeof expected === 'number') {
    assert.equal(typeof actual, 'number', `${where}: ${JSON.stringify(actual)} is not a number`);
    assert.ok(Math.abs(actual - expected) <= epsilon, `${where}: ${actual} vs ${expected}`);
    return;
  }
  if (expected === null || typeof expected !== 'object') {
    assert.equal(actual, expected, where);
    return;
  }
  assert.equal(typeof actual, 'object', where);
  assert.deepEqual(Object.keys(actual ?? {}).sort(), Object.keys(expected).sort(), `${where}: keys`);
  for (const name of Object.keys(expected)) {
    assertClose(actual[name], expected[name], `${where}.${name}`, epsilon);
  }
}

const COMMON = { color_primary: '#f59e0b', logo: 'media/logo.png', on_screen_text: 'The brake engages if the rope snaps', section: 'How it works' };
const CASES = {
  image_motion: [{}, { ...COMMON, image: 'media/image.jpg', motion: 'pan_left' }, { image: 'media/image.jpg', motion: 'zoom_out', fade_in_ms: 0 }, { image: 'media/image.jpg', motion: 'bogus', fade_out_ms: 0 }, { image: '../etc/passwd' }],
  timeline: [{}, { ...COMMON, year: '1854', label: 'Elisha Otis demonstrates the safety brake' }, { year: 'Long year label', label: 'x'.repeat(130), fade_out_ms: 0 }, { year: 1854 }],
  labeled_diagram: [{}, { ...COMMON, image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl' }, { title: 'A very long technical title for a diagram', fade_in_ms: 0 }],
  narrator_card: [{}, { ...COMMON, channel_name: 'Everyday Engineering', fade_in_ms: 150, fade_out_ms: 350 }, { channel_name: 'A channel with a rather long name', section: '' }],
  // 4 s clip: 127 frames = slowdown, 9 frames = trim, 900 frames = 0.8× + hold with zoom; 1 s clip: hold at 127 too.
  character_clip: [
    {},
    { ...COMMON, clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25 },
    { clip: 'media/clip.mov', clip_frames: 30, clip_fps: 30, fade_in_ms: 0 },
    { clip: 'media/clip.mp4', clip_frames: '100', clip_fps: '25', fade_out_ms: 0 },
    { clip: '../x.mp4', clip_frames: 100, clip_fps: 25 },
    { clip: 'media/clip.mp4', clip_frames: 0, clip_fps: 25 },
  ],
};

describe('Remotion tweens = the HTML templates (vm, real SceneKit, recording GSAP stub)', () => {
  it('covers every scene template that Remotion has (every HyperFrames one except lottie, decision 107)', () => {
    assert.deepEqual([...REMOTION_TEMPLATES].sort(), TEMPLATE_KEYS.filter((key) => key !== 'lottie').sort());
    assert.deepEqual(Object.keys(CASES).sort(), [...REMOTION_TEMPLATES].sort());
    assert.deepEqual(Object.keys(SCENES).sort(), [...REMOTION_TEMPLATES].sort());
  });

  for (const [key, cases] of Object.entries(CASES)) {
    for (const [index, variables] of cases.entries()) {
      for (const frames of [127, 9, 900]) {
        it(`${key} #${index + 1}, ${frames} frames`, async () => {
          const html = await htmlTweens(key, variables, frames);
          const ours = remotionTweens(key, variables, frames);
          assert.ok(html.tweens.length > 0, 'the HTML template adds tweens');
          assert.deepEqual(ours.tweens.map((tween) => `${tween.method} ${tween.target}`), html.tweens.map((tween) => `${tween.method} ${tween.target}`), 'same tweens in the same order');
          for (const [position, tween] of html.tweens.entries()) {
            assertClose(ours.tweens[position], tween, `${key} tween ${position} (${tween.method} #${tween.target})`);
          }
          assert.deepEqual(html.sets.map((at) => Math.abs(at - html.duration) < 1e-9), [true], 'the HTML timeline ends at the root data-duration');
        });
      }
    }
  }

  it('character_clip: both pages zoom the clip only while its last frame is held, from where clipFit() says (1 → 1.04)', async () => {
    const variables = { clip: 'media/clip.mp4', clip_frames: 100, clip_fps: 25, fade_in_ms: 0, fade_out_ms: 0 };
    // [scene frames, expected zoom tween: null or [position, duration]] for a 4 s clip.
    for (const [frames, zoom] of [[90, null], [135, null], [150, null], [180, [5, 1]], [270, [5, 4]], [1200, [5, 35]]]) {
      for (const record of [await htmlTweens('character_clip', variables, frames), remotionTweens('character_clip', variables, frames)]) {
        const tweens = record.tweens.filter((tween) => tween.target === 'clip-frame');
        const fit = clipFit({ clipFrames: 100, clipFps: 25, sceneS: frames / FPS });
        if (zoom === null) {
          assert.deepEqual(tweens, [], `${frames} frames: ${fit.mode}, no zoom`);
          continue;
        }
        assert.equal(fit.mode, 'hold');
        assert.equal(tweens.length, 1, `${frames} frames`);
        assertClose(tweens[0].position, zoom[0], `${frames} frames position`);
        assertClose(tweens[0].to.duration, zoom[1], `${frames} frames duration`);
        assert.deepEqual([tweens[0].from, tweens[0].to.scale, tweens[0].to.ease], [{ scale: 1 }, HOLD_ZOOM, 'none']);
      }
    }
  });
});

describe('Remotion CSS = the HTML templates <style> blocks', () => {
  it('remotion/src/templates.css is exactly the generated file (node remotion/build.mjs --print-css)', async () => {
    const committed = await readFile(path.join(RENDERER_ROOT, 'remotion', 'src', 'templates.css'), 'utf8');
    assert.equal(committed, await generateTemplatesCss(), 'regenerate it: docker compose run --rm --no-deps -T renderer node remotion/build.mjs --print-css');
  });

  it('every declaration of every template reaches the generated CSS, scoped to its template', async () => {
    const css = await generateTemplatesCss();
    assert.deepEqual(CSS_TEMPLATE_KEYS, REMOTION_TEMPLATES);
    for (const key of REMOTION_TEMPLATES) {
      const html = await readFile(path.join(TEMPLATES_ROOT, key, 'landscape', 'index.html'), 'utf8');
      for (const block of styleBlocks(html)) {
        for (const declaration of block.split(/[;{}]/).map((part) => part.trim()).filter((part) => /^[a-z-]+\s*:/.test(part))) {
          assert.ok(css.includes(declaration), `${key}: ${declaration}`);
        }
      }
      for (const id of idsOf(html).filter((name) => name !== 'root')) {
        if (new RegExp(`#${id}\\b`).test(styleBlocks(html).join('\n'))) {
          assert.match(css, new RegExp(`#root\\[data-composition-id="${key}"\\][^{]*#${id}\\b`), `${key}: #${id} scoped`);
        }
      }
    }
  });

  it('scopes selectors and refuses CSS it cannot carry over', () => {
    const rules = scopeTemplateCss('html, body, #root { width: 1px; }\n#a, #b:empty { x: 1; }\n#root .c > * { y: 2; }', 'k');
    assert.deepEqual(rules.shared, ['html, body, #root { width: 1px; }']);
    assert.deepEqual(rules.scoped, ['#root[data-composition-id="k"] #a,\n#root[data-composition-id="k"] #b:empty { x: 1; }', '#root[data-composition-id="k"] .c > * { y: 2; }']);
    assert.throws(() => scopeTemplateCss('@media (min-width: 1px) { #a { x: 1; } }', 'k'), /at-rules are not supported/);
    assert.throws(() => scopeTemplateCss('#a { x: 1; } stray', 'k'), /could not parse/);
  });
});
