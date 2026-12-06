import assert from 'node:assert/strict';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import { CLIP_PLACEHOLDER } from '../lib/clip.mjs';
import { compositionDurationSeconds } from '../lib/composition.mjs';
import { SHARED_DIR, TEMPLATE_KEYS, TEMPLATES_ROOT, durationAttributes, formatSeconds, framesToSeconds, setCompositionDuration, stageTemplate } from '../lib/templates.mjs';

const COMMON = {
  duration_s: 5, fade_in_ms: 300, fade_out_ms: 300, fade_color: '',
  color_primary: '#1e40af', color_background: '#0f172a', color_text: '#f8fafc',
  font_heading: 'Inter', font_body: 'Inter', logo: '', section: '', on_screen_text: '',
};
const SPECIFIC = {
  image_motion: { image: '', motion: 'zoom_in' },
  timeline: { year: '', label: '' },
  labeled_diagram: { image: '', title: '', highlight_label: '' },
  narrator_card: { channel_name: '' },
  character_clip: { clip: '', clip_frames: 0, clip_fps: 0 },
  lottie: { animation: '', animation_frames: 0, animation_fps: 0, loopable: false, layout: 'full' },
};

const html = (key) => readFile(path.join(TEMPLATES_ROOT, key, 'landscape', 'index.html'), 'utf8');

function declarations(source) {
  const match = /data-composition-variables='([^']*)'/.exec(source);
  assert.ok(match, 'variables declared on <html>');

  return JSON.parse(match[1]);
}

/** Loads _shared/scene.js into a sandbox and returns window.SceneKit. */
async function sceneKit() {
  const source = await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8');
  const context = vm.createContext({ Intl, window: {} });
  vm.runInContext(source, context);

  return context.window.SceneKit;
}

describe('scene templates (static)', () => {
  it('thumbnail: 1280×720, one data-duration (the root\'s, 1), the variables T15 sends, textContent only', async () => {
    const source = await html('thumbnail');
    assert.deepEqual(durationAttributes(source), ['1']);
    assert.equal(compositionDurationSeconds(source), 1);
    assert.match(source, /<div id="root" class="layout-left" data-composition-id="thumbnail" data-width="1280" data-height="720" data-duration="1">/);
    const declared = Object.fromEntries(declarations(source).map((entry) => [entry.id, entry.default]));
    assert.deepEqual(declared, {
      art: '', text: '', layout: 'left', color_primary: '#1e40af', color_background: '#0f172a', color_text: '#f8fafc',
      font_heading: 'Inter', logo: '',
    });
    assert.ok(source.includes("window.__timelines['thumbnail'] = tl;"));
    assert.deepEqual([...source.matchAll(/<script src="([^"]+)"/g)].map((match) => match[1]), ['_vendor/gsap.min.js', '_shared/scene.js']);
    assert.ok(source.includes('kit.setText(headline, text);'), 'the headline goes through SceneKit.setText');
    const kit = await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8');
    assert.ok(/textContent/.test(kit), 'SceneKit writes text with textContent');
    for (const forbidden of ['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'Function(']) {
      assert.ok(!source.includes(forbidden), `${forbidden} is not used`);
    }
    assert.ok(!/https?:/i.test(source.replace(/<!--[\s\S]*?-->/g, '')), 'no URL');
  });
  it('has the scene keys of decisions 76–78, 89, 104 and 107 plus the thumbnail still (decision 99) and the generated_animation guard folder (decision 110), and only them', async () => {
    const folders = (await readdir(TEMPLATES_ROOT, { withFileTypes: true })).filter((entry) => entry.isDirectory()).map((entry) => entry.name).sort();
    assert.deepEqual(folders, [SHARED_DIR, 'thumbnail', 'generated_animation', ...TEMPLATE_KEYS].sort());
  });

  for (const key of TEMPLATE_KEYS) {
    it(`${key}: one data-duration (the root's), equal to the duration_s default`, async () => {
      const source = await html(key);
      assert.deepEqual(durationAttributes(source), ['5']);
      assert.equal(compositionDurationSeconds(source), 5);
      assert.match(source, new RegExp(`<div id="root" data-composition-id="${key}" data-width="1920" data-height="1080" data-duration="5">`));
      assert.equal(declarations(source).find((entry) => entry.id === 'duration_s').default, 5);
    });

    it(`${key}: declares the common and its own variables with their defaults`, async () => {
      const declared = Object.fromEntries(declarations(await html(key)).map((entry) => [entry.id, entry.default]));
      assert.deepEqual(declared, { ...COMMON, ...SPECIFIC[key] });
    });

    it(`${key}: registers its timeline under its composition id and loads only local scripts`, async () => {
      const source = await html(key);
      assert.ok(source.includes(`window.__timelines['${key}'] = tl;`));
      const scripts = [...source.matchAll(/<script src="([^"]+)"/g)].map((match) => match[1]);
      // lottie loads its network guard first (lottie-guard.js, T22d): it must run before the module that imports dotLottie.
      const guard = key === 'lottie' ? ['lottie-guard.js'] : [];
      assert.deepEqual(scripts, [...guard, '_vendor/gsap.min.js', '_shared/scene.js']);
      assert.deepEqual([...source.matchAll(/<link [^>]*href="([^"]+)"/g)].map((match) => match[1]), ['_shared/scene.css']);
      // Static sources: the two scripts and, on <img>, only the transparent 1×1 placeholder (scripts set the media path);
      // character_clip's <video> has the placeholder the service replaces with the fitted clip (lib/clip.mjs).
      const placeholder = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
      const allowed = ['_vendor/gsap.min.js', '_shared/scene.js', '_shared/scene.css', placeholder, ...guard, ...(key === 'character_clip' ? [CLIP_PLACEHOLDER] : [])];
      const sources = [...source.matchAll(/\s(?:src|href)="([^"]*)"/g)].map((match) => match[1]);
      assert.ok(sources.every((value) => allowed.includes(value)), sources.join(', '));
      assert.ok(!/https?:/i.test(source.replace(/<!--[\s\S]*?-->/g, '')), 'no URL');
    });
  }

  it('character_clip: one muted, timed <video> with the service placeholder, inside an untimed wrapper; no other timed element', async () => {
    const source = (await html('character_clip')).replace(/<!--[\s\S]*?-->/g, '');
    const videos = [...source.matchAll(/<video\b[^>]*>/g)].map((match) => match[0]);
    assert.deepEqual(videos, [`<video id="clip" data-start="0" muted playsinline src="${CLIP_PLACEHOLDER}">`]);
    assert.equal(source.split(`src="${CLIP_PLACEHOLDER}"`).length - 1, 1, 'exactly one placeholder (lib/clip.mjs withFittedSource)');
    assert.match(source, /<div id="clip-frame" class="layer full">\s*<video id="clip"/);
    assert.equal([...source.matchAll(/\sdata-start="/g)].length, 1, 'the video is the only timed element (lint: at most 3; layers static)');
    assert.ok(!/<video[^>]*data-duration/.test(source), 'the video has no data-duration (the root has the only one)');
    assert.ok(!/data-has-audio/.test(source), 'never plays the clip sound');
    assert.ok(source.includes("tl.fromTo(kit.byId('clip-frame'), { scale: 1 }, { scale: 1.04"), 'the hold zoom animates the wrapper, not the timed <video>');
  });

  it('uses textContent and deterministic motion only (templates and _shared)', async () => {
    const sources = [
      ...await Promise.all([...TEMPLATE_KEYS, 'thumbnail'].map(html)),
      await readFile(path.join(TEMPLATES_ROOT, 'lottie', 'landscape', 'lottie-fit.js'), 'utf8'),
      await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8'),
      await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.css'), 'utf8'),
    ];
    for (const source of sources) {
      for (const forbidden of ['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'Function(', 'Math.random', 'Date.now', 'new Date', 'requestAnimationFrame', 'setTimeout', 'setInterval', 'fetch(', 'XMLHttpRequest', '@import', 'url(']) {
        assert.ok(!source.includes(forbidden), `${forbidden} is not used`);
      }
    }
  });

  it('writes the scene length into the only data-duration (what T14c does)', async () => {
    const source = await html('timeline');
    const written = setCompositionDuration(source, 7.25);
    assert.equal(compositionDurationSeconds(written), 7.25);
    assert.deepEqual(durationAttributes(written), ['7.25']);
    assert.equal(formatSeconds(1 / 3), '0.333333');
    assert.equal(formatSeconds(4.21), '4.21');
    assert.equal(formatSeconds(5), '5');
    assert.equal(framesToSeconds(127, 30), '4.233333');
    assert.equal(framesToSeconds(50, 30), '1.666667');
    assert.equal(framesToSeconds(126, 30), '4.2');
    for (const frames of [1, 7, 29, 50, 127, 54_000]) {
      // HyperFrames renders ceil(data-duration × fps) frames (README "Frames"): the written value names exactly n.
      assert.equal(Math.ceil(Number(framesToSeconds(frames, 30)) * 30 - 1e-3), frames);
    }
    for (const bad of [0, -1, Number.NaN, Infinity, 86_401, '5', 1e-7]) {
      assert.throws(() => formatSeconds(bad), RangeError);
    }
    assert.throws(() => framesToSeconds(0, 30), RangeError);
    assert.throws(() => framesToSeconds(1.5, 30), RangeError);
    assert.throws(() => setCompositionDuration('<div data-duration="1"></div><div data-duration="2"></div>', 3), /exactly one/);
  });

  it('stages a scene folder: index.html with the duration, _shared/ and media/', async () => {
    const dir = await mkdtemp(path.join(tmpdir(), 'stage-'));
    try {
      const media = path.join(dir, 'source.jpg');
      await (await import('node:fs/promises')).writeFile(media, 'jpeg');
      const target = await stageTemplate({ key: 'image_motion', targetDir: path.join(dir, 'scene'), durationS: 4.2, media: { 'image.jpg': media } });
      assert.deepEqual((await readdir(target)).sort(), ['_shared', 'index.html', 'media']);
      assert.deepEqual((await readdir(path.join(target, '_shared'))).sort(), ['scene.css', 'scene.js']);
      assert.equal(await readFile(path.join(target, 'media', 'image.jpg'), 'utf8'), 'jpeg');
      assert.equal(compositionDurationSeconds(await readFile(path.join(target, 'index.html'), 'utf8')), 4.2);
      await assert.rejects(stageTemplate({ key: 'nope', targetDir: path.join(dir, 'x'), durationS: 1 }), /unknown template/);
    } finally {
      await rm(dir, { recursive: true, force: true });
    }
  });
});

describe('_shared/scene.js', () => {
  it('cleans text: control characters, whitespace, grapheme limit', async () => {
    const kit = await sceneKit();
    assert.equal(kit.text('  Hello\n\tworld\u0007  ', 120), 'Hello world');
    assert.equal(kit.text('<img src=x onerror=alert(1)>', 120), '<img src=x onerror=alert(1)>', 'kept as text (shown with textContent)');
    assert.equal(kit.text(1854, 20), '1854');
    assert.equal(kit.text({ a: 1 }, 20), '');
    assert.equal(kit.text(null, 20), '');
    assert.equal(kit.text('a'.repeat(130), 120), `${'a'.repeat(119)}\u2026`);
    const flags = '👋🏽'.repeat(5);
    assert.equal(kit.graphemes(kit.text(flags, 3)).length, 3, 'cut on graphemes, not code units');
  });

  it('accepts only media paths under media/', async () => {
    const kit = await sceneKit();
    assert.equal(kit.media('media/image.jpg'), 'media/image.jpg');
    assert.equal(kit.media(' media/sub/logo_2.png '), 'media/sub/logo_2.png');
    for (const bad of ['', 'image.jpg', '/media/x.jpg', 'media/../x.jpg', 'media/./x.jpg', 'https://e.com/x.jpg', 'media//x.jpg',
      'javascript:alert(1)', 'media/x.jpg?y', 'media/x".jpg', 'media/x y.jpg', 'data:image/png;base64,AAAA', 42, null]) {
      assert.equal(kit.media(bad), '', String(bad));
    }
  });

  it('validates colours, fonts, numbers and choices', async () => {
    const kit = await sceneKit();
    assert.equal(kit.color('#AABBCC', '#000000'), '#aabbcc');
    for (const bad of ['red', '#abc', '#aabbccdd', 'url(x)', '#aabbcc;x', 3]) {
      assert.equal(kit.color(bad, '#000000'), '#000000');
    }
    assert.equal(kit.font('Noto Serif', 'Inter'), 'Noto Serif');
    for (const bad of ['Inter", x', 'a;b', 'x'.repeat(61), '']) {
      assert.equal(kit.font(bad, 'Inter'), 'Inter');
    }
    assert.equal(kit.number('4.5', 5, 0.1, 10), 4.5);
    assert.equal(kit.number(99, 5, 0.1, 10), 10);
    assert.equal(kit.number('x', 5, 0.1, 10), 5);
    assert.equal(kit.choice('pan_left', ['zoom_in', 'pan_left'], 'zoom_in'), 'pan_left');
    assert.equal(kit.choice('spin', ['zoom_in', 'pan_left'], 'zoom_in'), 'zoom_in');
  });

  it('reads the common variables with defaults and keeps both fades inside the scene', async () => {
    const kit = await sceneKit();
    const defaults = kit.common({});
    assert.deepEqual({ ...defaults }, {
      duration: 5, fps: 30, fadeIn: 0.3, fadeOut: 0.3, fadeColor: '#0f172a', colorPrimary: '#1e40af', colorBackground: '#0f172a', colorText: '#f8fafc',
      fontHeading: 'Inter', fontBody: 'Inter', logo: '', section: '', onScreenText: '',
    });
    const first = kit.common({ duration_s: 4, fade_in_ms: 0, logo: 'https://e.com/l.png', on_screen_text: 'x'.repeat(200) });
    assert.equal(first.fadeIn, 0);
    assert.equal(first.logo, '');
    assert.equal(kit.graphemes(first.onScreenText).length, 120);
    const tiny = kit.common({ duration_s: 0.4, fade_in_ms: 300, fade_out_ms: 500 });
    assert.ok(Math.abs(tiny.fadeIn + tiny.fadeOut - 0.4) < 1e-9);
    const span = kit.span(tiny, 0.35);
    assert.ok(span.start <= span.end && span.end <= tiny.duration);
  });

  it('reads the scene length from the root data-duration; duration_s is only the fallback (L8)', async () => {
    const kit = await sceneKit();
    const root = (attributes) => ({ getAttribute: (name) => attributes[name] ?? null });
    assert.equal(kit.common({ duration_s: 9 }, root({ 'data-duration': '4.233333' })).duration, 4.233333);
    assert.equal(kit.common({ duration_s: 9 }, root({})).duration, 9);
    assert.equal(kit.common({ duration_s: 9 }, root({ 'data-duration': 'abc' })).duration, 9);
    assert.equal(kit.common({}, root({ 'data-duration': '0' })).duration, 5);
    // Frame time from the root fps (L9): default 30, data-fps when valid.
    assert.equal(kit.common({}, root({ 'data-duration': '2' })).fps, 30);
    assert.equal(kit.common({}, root({ 'data-duration': '2', 'data-fps': '60' })).fps, 60);
    assert.equal(kit.common({}, root({ 'data-fps': '-1' })).fps, 30);
    // Fades scaled against the root length, not duration_s.
    const short = kit.common({ duration_s: 10, fade_in_ms: 300, fade_out_ms: 300 }, root({ 'data-duration': '0.3' }));
    assert.ok(Math.abs(short.fadeIn + short.fadeOut - 0.3) < 1e-9);
  });

  it('fades to fade_color, defaulting to the background colour (decision 90)', async () => {
    const kit = await sceneKit();
    assert.equal(kit.common({ color_background: '#112233' }).fadeColor, '#112233');
    assert.equal(kit.common({ color_background: '#112233', fade_color: '#000000' }).fadeColor, '#000000');
    assert.equal(kit.common({ color_background: '#112233', fade_color: 'black' }).fadeColor, '#112233');
    const css = await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.css'), 'utf8');
    assert.match(css, /\.fade \{[^}]*background: var\(--fade-color, var\(--color-background\)\)/);
    assert.ok(!/\.fade \{[^}]*#000/.test(css), 'no dip to black');
  });
});
