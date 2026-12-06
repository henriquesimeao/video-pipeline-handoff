import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { describe, it } from 'node:test';
import { calculateMetadata } from '../remotion/src/metadata.js';
import { common, mediaUrl, text } from '../remotion/src/kit.js';
import { Timeline, ease } from '../remotion/src/motion.js';
import { SCENES } from '../remotion/src/scenes.js';
import { RENDERER_ROOT } from './support/helpers.mjs';
import { SHARED_DIR, TEMPLATES_ROOT } from '../lib/templates.mjs';

/**
 * The Remotion templates must move exactly like the HyperFrames ones. These tests run each template's tweens
 * (remotion/src/scenes.js) twice: on the pure evaluator Remotion uses (motion.js) and on the real GSAP build the
 * HyperFrames compositions load (GSAP_FILE, in the renderer image), and compare every tweened property on every
 * frame. They also check the variable cleaning against `_shared/scene.js` (SceneKit).
 */
const GSAP_FILE = process.env.GSAP_FILE ?? '/opt/renderer-vendor/gsap.min.js';
const hasGsap = existsSync(GSAP_FILE);

function loadGsap() {
  const module = { exports: {} };
  const context = vm.createContext({ module, exports: module.exports, setTimeout: () => 0, clearTimeout: () => {}, console });
  vm.runInContext(readFileSync(GSAP_FILE, 'utf8'), context);

  return module.exports.gsap ?? module.exports.default ?? context.gsap;
}

async function sceneKit() {
  const source = await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8');
  const context = vm.createContext({ Intl, window: {} });
  vm.runInContext(source, context);

  return context.window.SceneKit;
}

/** Stylesheet starting values of the tweened properties (the CSS of the templates). */
const CSS = { opacity: 0, x: 0, y: 0, xPercent: 0, scale: 1, scaleX: 1 };
const CSS_OPACITY_ONE = new Set(['image', 'panel-image', 'progress', 'accent', 'rule']);

/**
 * Records the template's tweens on both timelines. GSAP tweens plain objects (one per element id); the options
 * GSAP would treat as CSS (`transformOrigin`) are dropped for it.
 */
function bothTimelines(gsap, key, variables, frames, fps) {
  const scene = common(variables, frames, fps);
  const ours = new Timeline();
  const theirs = gsap.timeline({ paused: true });
  const targets = new Map();
  const target = (id, props) => {
    if (!targets.has(id)) {
      targets.set(id, {});
    }
    const object = targets.get(id);
    for (const prop of Object.keys(props)) {
      if (!(prop in object) && prop in CSS) {
        object[prop] = prop === 'opacity' && CSS_OPACITY_ONE.has(id) ? 1 : CSS[prop];
      }
    }
    return object;
  };
  const strip = (values) => Object.fromEntries(Object.entries(values).filter(([prop]) => prop !== 'transformOrigin'));
  const recorder = {
    fromTo(id, from, to, position) {
      ours.fromTo(id, from, to, position);
      theirs.fromTo(target(id, { ...from, ...to }), strip(from), strip(to), position);
      return recorder;
    },
    to(id, to, position) {
      ours.to(id, to, position);
      theirs.to(target(id, to), strip(to), position);
      return recorder;
    },
  };
  SCENES[key](variables)(recorder, scene);

  return { ours, theirs, targets, scene };
}

const VARIABLES = {
  image_motion: [{ image: 'media/image.jpg', motion: 'pan_left', on_screen_text: 'The brake engages if the rope snaps' }, { image: 'media/image.jpg', motion: 'zoom_out', fade_in_ms: 0 }],
  timeline: [{ year: '1854', label: 'Elisha Otis demonstrates the safety brake', section: 'History', on_screen_text: 'x' }, { year: 'Long year label', fade_out_ms: 0 }],
  labeled_diagram: [{ image: 'media/image.jpg', title: 'Safety brake', highlight_label: 'Spring pawl', section: 'How it works', on_screen_text: 'y' }],
  narrator_card: [{ channel_name: 'Everyday Engineering', section: 'How it works', logo: 'media/logo.png', fade_in_ms: 150, fade_out_ms: 350 }],
  // A 1 s clip: held (with the zoom) at 47, 120 and 900 frames.
  character_clip: [{ clip: 'media/clip.mp4', clip_frames: 25, clip_fps: 25, on_screen_text: 'Cogwick points at the counterweight', logo: 'media/logo.png' }],
};

describe('Remotion timelines = GSAP (same tweens, every frame)', { skip: hasGsap ? false : `no GSAP at ${GSAP_FILE} (renderer image only)` }, () => {
  for (const [key, cases] of Object.entries(VARIABLES)) {
    for (const [index, variables] of cases.entries()) {
      for (const frames of [120, 47, 900]) {
        it(`${key} #${index + 1}, ${frames} frames`, () => {
          const gsap = loadGsap();
          const { ours, theirs, targets } = bothTimelines(gsap, key, variables, frames, 30);
          let compared = 0;
          for (let frame = 0; frame < frames; frame += 1) {
            const t = frame / 30;
            theirs.seek(t, false);
            for (const [id, object] of targets) {
              for (const [prop, expected] of Object.entries(object).filter(([name]) => name in CSS)) {
                const fallback = prop === 'opacity' && CSS_OPACITY_ONE.has(id) ? 1 : CSS[prop];
                const actual = ours.value(id, prop, t, fallback);
                // GSAP rounds plain-object values (and time) internally: 1e-4 px or opacity is far below a pixel or an 8-bit step.
                assert.ok(Math.abs(actual - expected) < 1e-4, `${key} frame ${frame} #${id}.${prop}: ours ${actual}, GSAP ${expected}`);
                compared += 1;
              }
            }
          }
          assert.ok(compared > frames, `compared ${compared} values`);
        });
      }
    }
  }
});

describe('Remotion motion helpers', () => {
  it('eases like GSAP at known points', () => {
    assert.equal(ease('none')(0.3), 0.3);
    assert.equal(ease('power1.out')(0.5), 0.75);
    assert.equal(ease('power1.in')(0.5), 0.25);
    assert.equal(ease('power2.out')(0.5), 0.875);
    assert.equal(ease('power3.out')(0.5), 0.9375);
    assert.ok(Math.abs(ease('sine.inOut')(0.25) - (1 - Math.cos(Math.PI / 4)) / 2) < 1e-12);
    assert.ok(ease('back.out(2)')(0.6) > 1, 'back overshoots');
    assert.equal(ease('back.out(2)')(1), 1);
    assert.throws(() => ease('elastic.out'), /unsupported ease/);
  });

  it('writes transforms like GSAP (translate %, translate px, scale) and keeps CSS values when nothing tweens', () => {
    const tl = new Timeline();
    tl.fromTo('a', { opacity: 0, x: -40, scale: 0.85, transformOrigin: '0% 50%' }, { opacity: 1, x: 0, scale: 1, duration: 1, ease: 'none' }, 1);
    assert.deepEqual(tl.style('a', 0, { opacity: 0 }), { opacity: 0, transform: 'translate(0%, 0%) translate(-40px, 0px) scale(0.85, 0.85)', transformOrigin: '0% 50%' });
    assert.deepEqual(tl.style('a', 1.5), { opacity: 0.5, transform: 'translate(0%, 0%) translate(-20px, 0px) scale(0.925, 0.925)', transformOrigin: '0% 50%' });
    assert.deepEqual(tl.style('b', 1), {});
    const scaleX = new Timeline().fromTo('p', { scaleX: 0 }, { scaleX: 0.5, duration: 1, ease: 'none' }, 0);
    assert.equal(scaleX.style('p', 0.5).transform, 'translate(0%, 0%) translate(0px, 0px) scale(0.25, 1)');
  });

  it('a fromTo with immediateRender: false waits; a to starts where the property is', () => {
    const tl = new Timeline();
    tl.fromTo('fade', { opacity: 1 }, { opacity: 0, duration: 1, ease: 'none' }, 0);
    tl.fromTo('fade', { opacity: 0 }, { opacity: 1, duration: 1, ease: 'none', immediateRender: false }, 3);
    assert.deepEqual([0, 0.5, 2, 3.5, 9].map((t) => tl.value('fade', 'opacity', t, 0)), [1, 0.5, 0, 0.5, 1]);
    const out = new Timeline().fromTo('l', { x: -40 }, { x: 0, duration: 1, ease: 'none' }, 0).to('l', { x: -20, duration: 1, ease: 'none' }, 2);
    assert.deepEqual([0.5, 1.5, 2.5, 3].map((t) => out.value('l', 'x', t, 0)), [-20, 0, -10, -20]);
  });
});

describe('Remotion variable cleaning = _shared/scene.js', () => {
  it('reads the common variables like SceneKit.common (length from frames / fps)', async () => {
    const kit = await sceneKit();
    const cases = [
      {},
      { fade_in_ms: 0, fade_out_ms: 350, fade_color: '#FF0000', color_primary: 'red', font_heading: 'Noto Sans', logo: 'media/l.png', section: ' A\u0000  b ', on_screen_text: 'x'.repeat(130) },
      { fade_in_ms: 4000, fade_out_ms: 4000, color_background: '#112233', font_body: 'bad;font', logo: '../etc/passwd', duration_s: 99 },
      { fade_in_ms: '150', fade_out_ms: 'abc', logo: 'https://example.com/x.png' },
    ];
    for (const variables of cases) {
      const frames = 127;
      const root = { getAttribute: (name) => ({ 'data-duration': String(frames / 30), 'data-fps': null })[name] ?? null };
      const expected = JSON.parse(JSON.stringify(kit.common(variables, root)));
      const actual = common(variables, frames, 30);
      for (const [name, value] of Object.entries(expected)) {
        if (typeof value === 'number') {
          assert.ok(Math.abs(actual[name] - value) < 1e-9, `${name}: ${actual[name]} vs ${value} for ${JSON.stringify(variables)}`);
        } else {
          assert.equal(actual[name], value, `${name} for ${JSON.stringify(variables)}`);
        }
      }
    }
    assert.equal(text('👋🏽'.repeat(30), 20), kit.text('👋🏽'.repeat(30), 20));
  });

  it('builds media URLs only on the per-job 127.0.0.1 server, path segments encoded', () => {
    const base = 'http://127.0.0.1:43123/0b6f0a52-2f3a-4c1e-9a55-1f6a7c3d9e10';
    assert.equal(mediaUrl(base, 'media/a b.jpg'), `${base}/media/a%20b.jpg`);
    assert.equal(mediaUrl(base, ''), '');
    assert.equal(mediaUrl('https://example.com/x', 'media/a.jpg'), '');
    assert.equal(mediaUrl('', 'media/a.jpg'), '');
  });

  it('takes durationInFrames and fps from the request (calculateMetadata), never a default', () => {
    assert.deepEqual(calculateMetadata({ props: { frames: 127, fps: 30 } }), { durationInFrames: 127, fps: 30 });
    assert.throws(() => calculateMetadata({ props: { frames: 0, fps: 30 } }), /frames must be an integer/);
    assert.throws(() => calculateMetadata({ props: { frames: 12.5, fps: 30 } }), /frames must be an integer/);
    assert.throws(() => calculateMetadata({ props: { frames: 10, fps: 0 } }), /fps must be an integer/);
  });

  it('Remotion sources stay deterministic and text-only (no random, timers, network, raw HTML)', async () => {
    const dir = path.join(RENDERER_ROOT, 'remotion', 'src');
    for (const file of ['components.jsx', 'kit.js', 'motion.js', 'scenes.js', 'clip-fit.js', 'metadata.js', 'Root.jsx', 'index.jsx', 'templates/ImageMotion.jsx', 'templates/TimelineScene.jsx', 'templates/LabeledDiagram.jsx', 'templates/NarratorCard.jsx', 'templates/CharacterClip.jsx']) {
      const source = await readFile(path.join(dir, file), 'utf8');
      for (const forbidden of [/Math\.random/, /setTimeout|setInterval|requestAnimationFrame/, /Date\.now|new Date/, /dangerouslySetInnerHTML|innerHTML/, /fetch\(|XMLHttpRequest|https?:\/\/(?!127\.0\.0\.1)/]) {
        assert.ok(!forbidden.test(source), `${file} matches ${forbidden}`);
      }
    }
  });
});
