import assert from 'node:assert/strict';
import { link, mkdir, mkdtemp, readFile, readdir, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import vm from 'node:vm';
import { REMOTION_TEMPLATES } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { LOTTIE_MAX_FRAMES, LOTTIE_MAX_SPEED, LOTTIE_MIN_SPEED, lottieFit, lottieFrameAt, sceneFramesFor } from '../lib/lottie-fit.mjs';
import { lottieVariables } from '../lib/lottie.mjs';
import { TEMPLATE_KEYS, TEMPLATES_ROOT, SHARED_DIR, stageTemplate } from '../lib/templates.mjs';
import { DOTLOTTIE_FILES, MANIFEST, VendorVersions, installVendorPackage, readVendorLock, readVendorVersion, sha256File } from '../lib/vendor.mjs';
import { FAKE_DOTLOTTIE_FILES, FAKE_DOTLOTTIE_VERSION, RENDERER_ROOT, makeDotlottieDir, makeMediaRoot, readCalls, startService, waitFor } from './support/helpers.mjs';
import { makeDotLottie, makeLottieAnimation } from './support/lottie-fixtures.mjs';

const TEMPLATE_DIR = path.join(TEMPLATES_ROOT, 'lottie', 'landscape');
const close = (actual, expected, message) => assert.ok(Math.abs(actual - expected) < 1e-9, `${message}: ${actual} ≠ ${expected}`);
/** Plan for a scene of `seconds` at 30 fps. */
const fit = (animationFrames, animationFps, seconds, loopable = false) => lottieFit({ animationFrames, animationFps, sceneFrames: Math.round(seconds * 30), fps: 30, loopable });

describe('lottie fit (lib/lottie-fit.mjs)', () => {
  it('the page uses a byte-identical copy (templates/hyperframes/lottie/landscape/lottie-fit.js)', async () => {
    const source = await readFile(path.join(RENDERER_ROOT, 'lib', 'lottie-fit.mjs'), 'utf8');
    const copy = await readFile(path.join(TEMPLATE_DIR, 'lottie-fit.js'), 'utf8');
    assert.equal(copy, source, 'refresh it: cp renderer/lib/lottie-fit.mjs renderer/templates/hyperframes/lottie/landscape/lottie-fit.js');
    assert.ok(!/\bimport\b/.test(source.replace(/\/\*[\s\S]*?\*\//g, '')), 'no imports: the same file runs in Node and in the page');
  });

  it('loopable: natural speed, wraps at the animation length, whatever the rate', () => {
    for (const seconds of [0.5, 2, 5, 61]) {
      const plan = fit(60, 30, seconds, true);
      assert.equal(plan.mode, 'loop');
      assert.equal(plan.speed, 1);
    }
    const plan = fit(60, 30, 5, true);
    assert.equal(lottieFrameAt(plan, 0), 0);
    assert.equal(lottieFrameAt(plan, 1), 30);
    assert.equal(lottieFrameAt(plan, 59 / 30), 59);
    assert.equal(lottieFrameAt(plan, 2), 0, 'frame 60 is frame 0 of the next loop');
    assert.equal(lottieFrameAt(plan, 61 / 30), 1);
    assert.equal(lottieFrameAt(plan, 4.5), 15);
    // 25 fps animation in a 30 fps scene: 25 frames per second, wrapping every 2.4 s.
    const pal = fit(60, 25, 5, true);
    close(lottieFrameAt(pal, 2.4), 0, 'wraps at 60 / 25 s');
    close(lottieFrameAt(pal, 1 / 30), 25 / 30, 'fractional frame between two scene frames');
  });

  it('stretch: 0.8 ≤ rate ≤ 1.25 fills the scene exactly (boundaries included)', () => {
    // 60 frames at 30 fps = 2 s. Scene 2.5 s → rate 0.8 (slowest); 2 s → 1; 1.6 s → 1.25 (fastest).
    for (const [seconds, rate] of [[2.5, 0.8], [2, 1], [1.6, 1.25], [2.4, 2 / 2.4]]) {
      const plan = fit(60, 30, seconds);
      assert.equal(plan.mode, 'stretch', `${seconds} s`);
      close(plan.speed, rate, `${seconds} s speed`);
      close(plan.rate, rate, `${seconds} s rate`);
      // The animation's end lands on the scene's end: frame = t × frames / scene length.
      close(lottieFrameAt(plan, seconds / 2), 30, `${seconds} s: half way`);
      const lastSceneFrame = (Math.round(seconds * 30) - 1) / 30;
      close(lottieFrameAt(plan, lastSceneFrame), Math.min(59, 60 * lastSceneFrame / seconds), `${seconds} s: last scene frame`);
    }
    assert.equal(fit(60, 30, 2.5).mode, 'stretch');
    assert.equal(LOTTIE_MIN_SPEED, 0.8);
    assert.equal(LOTTIE_MAX_SPEED, 1.25);
  });

  it('cut: rate > 1.25 plays at natural speed and stops with the scene', () => {
    // 1.6 s is 1.25 (stretch); 48 frames = 1.6 s, 47 frames = 1.5667 s → rate 1.277 → cut.
    assert.equal(lottieFit({ animationFrames: 60, animationFps: 30, sceneFrames: 48, fps: 30 }).mode, 'stretch');
    const plan = lottieFit({ animationFrames: 60, animationFps: 30, sceneFrames: 47, fps: 30 });
    assert.equal(plan.mode, 'cut');
    assert.equal(plan.speed, 1);
    for (const seconds of [1, 1.5]) {
      const cut = fit(60, 30, seconds);
      assert.equal(cut.mode, 'cut', `${seconds} s`);
      assert.equal(lottieFrameAt(cut, 0.5), 15);
      assert.equal(lottieFrameAt(cut, (seconds * 30 - 1) / 30), seconds * 30 - 1, 'last scene frame = natural frame');
    }
  });

  it('hold: rate < 0.8 plays at 0.8× and holds the last frame', () => {
    // 2 s animation, 3 s scene: rate 0.667 → 0.8×, frame 59 reached at 59 / 24 = 2.458 s, held after.
    const plan = fit(60, 30, 3);
    assert.equal(plan.mode, 'hold');
    assert.equal(plan.speed, 0.8);
    close(plan.holdFromS, 59 / 24, 'hold start');
    close(lottieFrameAt(plan, 1), 24, '0.8 × 30 frames per second');
    assert.equal(lottieFrameAt(plan, 2.5), 59);
    assert.equal(lottieFrameAt(plan, 89 / 30), 59);
    // Just below the stretch boundary (2.5 s) it holds; at it, it stretches.
    assert.equal(lottieFit({ animationFrames: 60, animationFps: 30, sceneFrames: 76, fps: 30 }).mode, 'hold');
    assert.equal(lottieFit({ animationFrames: 60, animationFps: 30, sceneFrames: 75, fps: 30 }).mode, 'stretch');
  });

  it('works with 23.976, 25, 29.97 and 60 fps animations', () => {
    const cases = [
      // [frames, fps, scene seconds, expected mode, expected speed]
      [48, 24000 / 1001, 2.4, 'stretch', (48 / (24000 / 1001)) / 2.4],
      [48, 24000 / 1001, 1.5, 'cut', 1],
      [48, 24000 / 1001, 4, 'hold', 0.8],
      [100, 25, 4, 'stretch', 1],
      [100, 25, 3.2, 'stretch', 1.25],
      [100, 25, 5, 'stretch', 0.8],
      [100, 25, 5.1, 'hold', 0.8],
      [90, 30000 / 1001, 3, 'stretch', (90 / (30000 / 1001)) / 3],
      [120, 60, 2, 'stretch', 1],
      [120, 60, 1, 'cut', 1],
    ];
    for (const [frames, fps, seconds, mode, speed] of cases) {
      const plan = fit(frames, fps, seconds);
      assert.equal(plan.mode, mode, `${frames} frames at ${fps} fps into ${seconds} s`);
      close(plan.speed, speed, `${frames} @ ${fps} into ${seconds} s speed`);
      close(lottieFrameAt(plan, 0.5), Math.min(frames - 1, 0.5 * fps * speed), `${frames} @ ${fps}: frame at 0.5 s`);
      for (let k = 0; k < Math.round(seconds * 30); k += 1) {
        const frame = lottieFrameAt(plan, k / 30);
        assert.ok(frame >= 0 && frame <= frames - 1, `frame ${frame} inside the animation`);
      }
    }
    // 29.97 fps loop of 30 frames (1.001 s): frame 30 at 1.001 s is frame 0 again.
    close(lottieFrameAt(fit(30, 30000 / 1001, 4, true), 1.001), 0, '29.97 loop wraps');
    // 60 fps animation in a 30 fps scene: every second animation frame.
    assert.deepEqual([0, 1, 2, 3].map((k) => lottieFrameAt(fit(120, 60, 2), k / 30)), [0, 2, 4, 6]);
  });

  it('frame is a function of t only: whole frames are exact despite float error, never negative', () => {
    const plan = fit(60, 30, 2);
    for (let k = 0; k < 60; k += 1) {
      assert.equal(lottieFrameAt(plan, k / 30), k);
      assert.equal(lottieFrameAt(plan, k * (1 / 30)), k);
    }
    assert.equal(lottieFrameAt(plan, -1), 0);
    assert.equal(lottieFrameAt(plan, Number.NaN), 0);
    assert.equal(lottieFrameAt(plan, 99), 59);
  });

  it('refuses inputs without a usable length', () => {
    for (const bad of [
      { animationFrames: 0, animationFps: 30, sceneFrames: 30, fps: 30 },
      { animationFrames: 1.5, animationFps: 30, sceneFrames: 30, fps: 30 },
      { animationFrames: LOTTIE_MAX_FRAMES + 1, animationFps: 30, sceneFrames: 30, fps: 30 },
      { animationFrames: 60, animationFps: 0, sceneFrames: 30, fps: 30 },
      { animationFrames: 60, animationFps: '30', sceneFrames: 30, fps: 30 },
      { animationFrames: 60, animationFps: 30, sceneFrames: 0, fps: 30 },
      { animationFrames: 60, animationFps: 30, sceneFrames: 30, fps: Number.POSITIVE_INFINITY },
    ]) {
      assert.equal(lottieFit(bad), null, JSON.stringify(bad));
    }
  });

  it('scene frames from the root data-duration follow HyperFrames (README "Frames")', () => {
    assert.equal(sceneFramesFor(2.4, 30), 72);
    assert.equal(sceneFramesFor(4.233333, 30), 127);
    assert.equal(sceneFramesFor(1.666667, 30), 50);
    assert.equal(sceneFramesFor(4.21, 30), 127);
  });
});

describe('lottie variables (lib/lottie.mjs)', () => {
  const good = { animation: 'media/animation.json', animation_frames: 60, animation_fps: 29.97 };

  it('accepts what T22a sends, with loopable and layout optional', () => {
    assert.deepEqual(lottieVariables(good), { animation: 'media/animation.json', animationFrames: 60, animationFps: 29.97, loopable: false, layout: 'full' });
    assert.deepEqual(lottieVariables({ ...good, animation: 'media/animation.lottie', loopable: true, layout: 'right' }).layout, 'right');
    assert.equal(lottieVariables({ ...good, loopable: true }).loopable, true);
  });

  it('refuses bad values with invalid_value', () => {
    for (const bad of [
      { ...good, animation: 'media/animation.mp4' },
      { ...good, animation: 'animation.json' },
      { ...good, animation: 'media/../x.json' },
      { ...good, animation: 'https://e.com/a.json' },
      { ...good, animation: undefined },
      { ...good, animation_frames: '60' },
      { ...good, animation_frames: 0 },
      { ...good, animation_frames: 60.5 },
      { ...good, animation_frames: LOTTIE_MAX_FRAMES + 1 },
      { ...good, animation_fps: '30' },
      { ...good, animation_fps: 0 },
      { ...good, animation_fps: 241 },
      { ...good, loopable: 'yes' },
      { ...good, layout: 'left' },
    ]) {
      assert.throws(() => lottieVariables(bad), (error) => error.status === 422 && error.code === 'invalid_value', JSON.stringify(bad));
    }
  });
});

describe('lottie template (static)', () => {
  const html = () => readFile(path.join(TEMPLATE_DIR, 'index.html'), 'utf8');

  it('is a HyperFrames scene template only (decision 107)', () => {
    assert.ok(TEMPLATE_KEYS.includes('lottie'));
    assert.ok(!REMOTION_TEMPLATES.includes('lottie'));
  });

  it('plays dotLottie from _vendor/ and the fit from lottie-fit.js; never through window.__hfLottie', async () => {
    const source = await html();
    const imports = [...source.matchAll(/^\s*import\s+\{[^}]+\}\s+from\s+'([^']+)';/gm)].map((match) => match[1]);
    assert.deepEqual(imports, ['./_vendor/dotlottie/index.js', './lottie-fit.js']);
    assert.ok(source.includes("new URL('./_vendor/dotlottie/dotlottie-player.wasm', import.meta.url)"));
    assert.ok(!/__hfLottie\s*\.push|__hfLottie\s*=/.test(source), 'HyperFrames\' Lottie adapter would seek at natural speed');
    assert.ok(source.includes("window.addEventListener('hf-seek'"), 'frames come from the seek time');
    assert.ok(source.includes("window.__hf.buildReady['lottie']"), 'the load is a setup promise');
    for (const option of ['autoplay: false', 'loop: false', 'freezeOnOffscreen: false', 'devicePixelRatio: 1', 'autoResize: false']) {
      assert.ok(source.includes(option), option);
    }
    assert.ok(!/\sdata-start="/.test(source.replace(/<!--[\s\S]*?-->/g, '')), 'no timed element: the layers are static');
    assert.deepEqual([...source.matchAll(/<canvas\b[^>]*>/g)].map((match) => match[0]), ['<canvas id="anim" width="1728" height="876">']);
    assert.ok(!/<video|<audio/.test(source), 'muted: no media element');
  });

  /**
   * Runs the template's classic inline script in `vm` with the real SceneKit and a minimal DOM; returns the
   * stage box, the canvas size and the state handed to the module script.
   */
  async function runPage(variables, duration = '4') {
    const source = await html();
    const script = [...source.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]).join('\n');
    const elements = new Map();
    const element = (id) => {
      if (!elements.has(id)) {
        const classes = new Set();
        elements.set(id, {
          id, style: { setProperty() {} }, textContent: '', width: 0, height: 0,
          classList: { add: (name) => classes.add(name), contains: (name) => classes.has(name) },
          classes,
          setAttribute() {},
          getAttribute: (name) => (id === 'root' ? { 'data-duration': duration, 'data-composition-id': 'lottie' }[name] ?? null : null),
        });
      }
      return elements.get(id);
    };
    const listeners = {};
    const timeline = { fromTo() { return this; }, to() { return this; }, set() { return this; } };
    const window = {
      __hyperframes: { getVariables: () => variables },
      addEventListener: (type, listener) => { listeners[type] = listener; },
    };
    const context = vm.createContext({
      Intl, window, gsap: { timeline: () => timeline },
      document: { getElementById: element, querySelector: () => element('root') },
    });
    vm.runInContext(await readFile(path.join(TEMPLATES_ROOT, SHARED_DIR, 'scene.js'), 'utf8'), context);
    vm.runInContext(script, context);

    return { stage: element('stage').style, canvas: element('anim'), root: element('root'), state: window.__lottieScene, listeners, window };
  }

  it('full: contain-fit area above the lower third; right: the right half; the canvas buffer matches the box', async () => {
    const vars = { animation: 'media/animation.json', animation_frames: 60, animation_fps: 30 };
    const full = await runPage(vars);
    assert.deepEqual([full.stage.left, full.stage.top, full.stage.width, full.stage.height], ['96px', '150px', '1728px', '876px']);
    assert.deepEqual([full.canvas.width, full.canvas.height], [1728, 876]);
    assert.ok(full.root.classes.has('layout-full'));

    const withText = await runPage({ ...vars, on_screen_text: 'The brake engages if the rope snaps' });
    assert.deepEqual([withText.stage.top, withText.stage.height], ['150px', '630px']);
    // Lower third: bottom 120 px, at most two lines of 44 px × 1.25 + 46 px padding = 156 px → top at 804.
    assert.ok(150 + 630 <= 1080 - 120 - 156, 'the lower third never covers the animation');

    const right = await runPage({ ...vars, layout: 'right', on_screen_text: 'Gears trade speed for force' });
    assert.deepEqual([right.stage.left, right.stage.top, right.stage.width, right.stage.height], ['960px', '150px', '864px', '780px']);
    assert.deepEqual([right.canvas.width, right.canvas.height], [864, 780]);
    assert.ok(right.root.classes.has('layout-right'));
    const unknown = await runPage({ ...vars, layout: 'diagonal' });
    assert.ok(unknown.root.classes.has('layout-full'), 'unknown layout → full');
  });

  it('hands cleaned values to the module script and replays the seek time once the player is ready', async () => {
    const page = await runPage({ animation: 'media/animation.lottie', animation_frames: 60, animation_fps: 25, loopable: true }, '2.4');
    assert.equal(page.state.animation, 'media/animation.lottie');
    assert.deepEqual([page.state.frames, page.state.fps, page.state.loopable, page.state.duration, page.state.sceneFps], [60, 25, true, 2.4, 30]);
    page.listeners['hf-seek']({ detail: { time: 1.5 } });
    assert.equal(page.state.pendingTime, 1.5, 'kept until the player is ready');
    const drawn = [];
    page.state.renderAt = (t) => drawn.push(t);
    page.listeners['hf-seek']({ detail: { time: 2 } });
    assert.deepEqual(drawn, [2]);

    const bad = await runPage({ animation: 'https://e.com/a.json', animation_frames: 'x', animation_fps: -1, loopable: 'no' });
    assert.deepEqual([bad.state.animation, bad.state.frames, bad.state.fps, bad.state.loopable], ['', null, null, false]);
    assert.equal((await runPage({ animation: 'media/clip.mp4' })).state.animation, '', 'only .json and .lottie');
  });

  it('the network guard loads first; a refused request, a failed load or a length that differs from the file reject buildReady (T22d)', async () => {
    const source = await html();
    const body = source.slice(source.indexOf('<body>'));
    const scripts = [...body.matchAll(/<script\b([^>]*)>/g)].map((match) => match[1].trim());
    assert.deepEqual(scripts, ['src="lottie-guard.js"', 'src="_vendor/gsap.min.js"', 'src="_shared/scene.js"', '', 'type="module"'], 'the guard is the first script, before the module imports the library');
    const moduleSource = source.slice(source.indexOf('<script type="module">'));
    assert.ok(moduleSource.includes('window.__lottieNetworkGuard') && moduleSource.includes('guard.listen('), 'a refused request fails the render');
    assert.ok(moduleSource.indexOf('guard.listen(') < moduleSource.indexOf('new DotLottie('), 'listening before the player is created');
    assert.ok(moduleSource.includes("addEventListener('loadError'"), 'a failed load fails the render');
    assert.match(moduleSource, /animation_frames ' \+ state\.frames \+ ' but the player reports/);
    assert.match(moduleSource, /animation_fps ' \+ state\.fps \+ ' but the player reports/);
    assert.ok(!moduleSource.includes('console.warn'), 'a mismatch is an error, not a warning');
  });

  it('stageTemplate copies lottie-fit.js next to index.html (what Laravel copies)', async () => {
    const dir = await mkdtemp(path.join(tmpdir(), 'lottie-stage-'));
    try {
      const target = await stageTemplate({ key: 'lottie', targetDir: path.join(dir, 'scene'), durationS: 2.4 });
      assert.deepEqual((await readdir(target)).sort(), ['_shared', 'index.html', 'lottie-fit.js', 'lottie-guard.js']);
      assert.equal(await readFile(path.join(target, 'lottie-fit.js'), 'utf8'), await readFile(path.join(TEMPLATE_DIR, 'lottie-fit.js'), 'utf8'));
      assert.equal(await readFile(path.join(target, 'lottie-guard.js'), 'utf8'), await readFile(path.join(TEMPLATE_DIR, 'lottie-guard.js'), 'utf8'));
    } finally {
      await rm(dir, { recursive: true, force: true });
    }
  });
});

describe('vendor files (lib/vendor.mjs, vendor.lock.json)', () => {
  let dir;

  beforeEach(async () => {
    dir = await mkdtemp(path.join(tmpdir(), 'vendor-'));
  });

  afterEach(() => rm(dir, { recursive: true, force: true }));

  it('the lock pins the package.json / package-lock.json version and the T21 sha256 values', async () => {
    const [entry] = await readVendorLock(path.join(RENDERER_ROOT, 'vendor.lock.json'));
    const pkg = JSON.parse(await readFile(path.join(RENDERER_ROOT, 'package.json'), 'utf8'));
    const lock = JSON.parse(await readFile(path.join(RENDERER_ROOT, 'package-lock.json'), 'utf8'));
    const spike = JSON.parse(await readFile(path.join(RENDERER_ROOT, 'spikes', 'animation', 'libs.lock.json'), 'utf8'));
    assert.equal(entry.name, '@lottiefiles/dotlottie-web');
    assert.equal(pkg.dependencies[entry.name], entry.version);
    assert.equal(lock.packages[`node_modules/${entry.name}`].version, entry.version);
    const t21 = spike.packages.find((item) => item.name === entry.name);
    assert.equal(t21.version, entry.version);
    assert.deepEqual(entry.files.map((item) => [item.src, item.sha256]), t21.files.map((item) => [item.src, item.sha256]));
    assert.deepEqual(entry.files.map((item) => item.name), DOTLOTTIE_FILES);
    assert.equal(entry.dest, 'dotlottie');
  });

  it('install checks version and sha256, then writes the files and a manifest', async () => {
    const modules = path.join(dir, 'modules');
    const packageDir = path.join(modules, 'node_modules', '@x', 'lib');
    await mkdir(path.join(packageDir, 'dist'), { recursive: true });
    await writeFile(path.join(packageDir, 'package.json'), JSON.stringify({ version: '1.2.3' }));
    await writeFile(path.join(packageDir, 'dist', 'a.js'), 'a');
    const entry = { name: '@x/lib', version: '1.2.3', dest: 'x', files: [{ src: 'dist/a.js', name: 'a.js', sha256: await sha256File(path.join(packageDir, 'dist', 'a.js')) }] };
    const vendorRoot = path.join(dir, 'vendor');

    await assert.rejects(installVendorPackage({ ...entry, version: '1.2.4' }, { modulesDir: modules, vendorRoot }), /installed 1\.2\.3, locked 1\.2\.4/);
    await assert.rejects(installVendorPackage({ ...entry, files: [{ ...entry.files[0], sha256: '0'.repeat(64) }] }, { modulesDir: modules, vendorRoot }), /sha256/);
    await assert.rejects(readdir(vendorRoot), { code: 'ENOENT' }, 'nothing written on a mismatch');

    const target = await installVendorPackage(entry, { modulesDir: modules, vendorRoot });
    assert.deepEqual((await readdir(target)).sort(), ['a.js', MANIFEST]);
    assert.equal(await readVendorVersion(target, ['a.js']), '1.2.3');
  });

  it('a lock entry that could leave its folder is refused', async () => {
    const file = path.join(dir, 'lock.json');
    for (const files of [[{ src: '../x', name: 'x', sha256: '0'.repeat(64) }], [{ src: 'a', name: '../x', sha256: '0'.repeat(64) }], [{ src: 'a', name: MANIFEST, sha256: '0'.repeat(64) }]]) {
      await writeFile(file, JSON.stringify({ packages: [{ name: 'p', version: '1.0.0', dest: 'p', files }] }));
      await assert.rejects(readVendorLock(file), /invalid package entry/);
    }
  });

  it('a vendor folder is trusted only when every manifest file is there with its sha256', async () => {
    const vendor = await makeDotlottieDir(path.join(dir, 'dotlottie'));
    assert.equal(await readVendorVersion(vendor, DOTLOTTIE_FILES), FAKE_DOTLOTTIE_VERSION);
    assert.equal(await readVendorVersion(null), null);
    assert.equal(await readVendorVersion(path.join(dir, 'nope'), DOTLOTTIE_FILES), null);
    assert.equal(await readVendorVersion(vendor, [...DOTLOTTIE_FILES, 'extra.js']), null, 'a required file missing from the manifest');
    await writeFile(path.join(vendor, 'index.js'), 'changed');
    assert.equal(await readVendorVersion(vendor, DOTLOTTIE_FILES), null, 'sha256 mismatch');
    await rm(path.join(vendor, 'dotlottie-player.wasm'));
    assert.equal(await readVendorVersion(vendor, DOTLOTTIE_FILES), null, 'missing file');
  });

  it('versions are remembered: for good when found, 60 s when missing', async () => {
    let now = 0;
    const versions = new VendorVersions({ now: () => now });
    const vendor = path.join(dir, 'later');
    assert.equal(await versions.get(vendor, DOTLOTTIE_FILES), null);
    await makeDotlottieDir(vendor);
    assert.equal(await versions.get(vendor, DOTLOTTIE_FILES), null, 'still the cached miss');
    now = 61_000;
    assert.equal(await versions.get(vendor, DOTLOTTIE_FILES), FAKE_DOTLOTTIE_VERSION);
    await rm(vendor, { recursive: true });
    assert.equal(await versions.get(vendor, DOTLOTTIE_FILES), FAKE_DOTLOTTIE_VERSION, 'found once: kept for the process');
  });
});

describe('installVendor with dotLottie (lib/composition.mjs)', () => {
  let dir;
  let gsap;
  let dotlottie;

  beforeEach(async () => {
    dir = await mkdtemp(path.join(tmpdir(), 'install-vendor-'));
    gsap = path.join(dir, 'gsap.min.js');
    await writeFile(gsap, '/* gsap */');
    dotlottie = await makeDotlottieDir(path.join(dir, 'image-vendor'));
    await mkdir(path.join(dir, 'scene'));
  });

  afterEach(() => rm(dir, { recursive: true, force: true }));

  const scene = (...parts) => path.join(dir, 'scene', ...parts);

  it('writes GSAP and the dotLottie files, and overwrites its own earlier copy', async () => {
    await installVendor(scene(), gsap, { dotlottieDir: dotlottie });
    assert.deepEqual((await readdir(scene('_vendor'))).sort(), ['dotlottie', 'gsap.min.js']);
    assert.deepEqual((await readdir(scene('_vendor', 'dotlottie'))).sort(), [...DOTLOTTIE_FILES].sort());
    assert.equal(await readFile(scene('_vendor', 'dotlottie', 'index.js'), 'utf8'), FAKE_DOTLOTTIE_FILES['index.js']);
    await writeFile(scene('_vendor', 'dotlottie', 'index.js'), 'stale');
    await installVendor(scene(), gsap, { dotlottieDir: dotlottie });
    assert.equal(await readFile(scene('_vendor', 'dotlottie', 'index.js'), 'utf8'), FAKE_DOTLOTTIE_FILES['index.js']);
  });

  it('other pages get GSAP only', async () => {
    await installVendor(scene(), gsap);
    assert.deepEqual(await readdir(scene('_vendor')), ['gsap.min.js']);
  });

  it('replaces each file through a temporary name: a hard link to another copy keeps the original data (T22d L3)', async () => {
    const original = path.join(dir, 'original-index.js');
    await writeFile(original, 'ORIGINAL');
    await mkdir(scene('_vendor', 'dotlottie'), { recursive: true });
    await link(original, scene('_vendor', 'dotlottie', 'index.js'));
    await installVendor(scene(), gsap, { dotlottieDir: dotlottie });
    assert.equal(await readFile(original, 'utf8'), 'ORIGINAL', 'the file shared by the link is untouched');
    assert.equal(await readFile(scene('_vendor', 'dotlottie', 'index.js'), 'utf8'), FAKE_DOTLOTTIE_FILES['index.js']);
    assert.deepEqual((await readdir(scene('_vendor', 'dotlottie'))).sort(), [...DOTLOTTIE_FILES].sort(), 'no temporary file left');
  });

  it('a failed copy leaves no temporary file; one left by a killed service is removed, not refused (T22d L3)', async () => {
    const incomplete = path.join(dir, 'incomplete');
    await mkdir(incomplete);
    await writeFile(path.join(incomplete, 'index.js'), 'x');
    await writeFile(path.join(incomplete, 'dotlottie-player.wasm'), 'x');
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: incomplete }), { code: 'ENOENT' });
    assert.ok((await readdir(scene('_vendor', 'dotlottie'))).every((name) => !name.endsWith('.tmp')), 'no temporary file after the failure');

    await writeFile(scene('_vendor', 'dotlottie', `.index.js.${'a'.repeat(32)}.tmp`), 'half');
    await installVendor(scene(), gsap, { dotlottieDir: dotlottie });
    assert.deepEqual((await readdir(scene('_vendor', 'dotlottie'))).sort(), [...DOTLOTTIE_FILES].sort());

    await writeFile(scene('_vendor', 'dotlottie', '.evil.js.tmp'), 'x');
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { code: 'invalid_path' }, 'only our own temporary names');
  });

  it('refuses a _vendor/dotlottie that is a symlink, not a folder, or holds files that are not ours', async () => {
    const outside = path.join(dir, 'outside');
    await mkdir(outside);
    await mkdir(scene('_vendor'));
    await symlink(outside, scene('_vendor', 'dotlottie'));
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { status: 422, code: 'path_escape' });
    assert.deepEqual(await readdir(outside), [], 'nothing written through the link');
    await rm(scene('_vendor', 'dotlottie'));

    await writeFile(scene('_vendor', 'dotlottie'), 'file');
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { status: 422, code: 'invalid_path' });
    await rm(scene('_vendor', 'dotlottie'));

    await mkdir(scene('_vendor', 'dotlottie'));
    await writeFile(scene('_vendor', 'dotlottie', 'evil.js'), 'alert(1)');
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), (error) => error.code === 'invalid_path' && /evil\.js/.test(error.message));
    await rm(scene('_vendor', 'dotlottie', 'evil.js'));

    await symlink(path.join(outside, 'x.js'), scene('_vendor', 'dotlottie', 'index.js'));
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { status: 422, code: 'invalid_path' }, 'a symlinked file of ours');
    await rm(scene('_vendor', 'dotlottie', 'index.js'));

    await mkdir(scene('_vendor', 'dotlottie', 'index.js'));
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { status: 422, code: 'invalid_path' }, 'a folder named like our file');
  });

  it('refuses a _vendor that is a file', async () => {
    await writeFile(scene('_vendor'), 'x');
    await assert.rejects(installVendor(scene(), gsap, { dotlottieDir: dotlottie }), { status: 422, code: 'invalid_path' });
  });
});

describe('lottie scenes through the service (fake HyperFrames)', () => {
  let media;
  let callsFile;

  before(async () => {
    media = await makeMediaRoot();
  });

  after(() => media.cleanup());

  beforeEach(() => {
    callsFile = path.join(media.base, `calls-${Date.now()}-${Math.random()}.jsonl`);
    process.env.FAKE_CALLS_FILE = callsFile;
    process.env.FAKE_HF_MODE = 'ok';
  });

  afterEach(() => {
    delete process.env.FAKE_CALLS_FILE;
    delete process.env.FAKE_HF_MODE;
  });

  const variables = { animation: 'media/animation.json', animation_frames: 60, animation_fps: 30, loopable: false, layout: 'full' };

  async function lottieScene(name, { animation = true, lottieFile = false } = {}) {
    const target = path.join(media.mediaRoot, 'scenes', name);
    await stageTemplate({ key: 'lottie', targetDir: target, durationS: 2.4 });
    await mkdir(path.join(target, 'media'), { recursive: true });
    if (animation) {
      await writeFile(path.join(target, 'media', 'animation.json'), JSON.stringify(makeLottieAnimation()));
    }
    if (lottieFile) {
      await writeFile(path.join(target, 'media', 'animation.lottie'), makeDotLottie(makeLottieAnimation()));
    }

    return `scenes/${name}`;
  }

  async function finished(api, id) {
    return waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
    });
  }

  it('renders: writes _vendor/dotlottie/ next to GSAP; /health reports dotlottie', async () => {
    const api = await startService(media);
    try {
      const health = await api.request('GET', '/health', { token: null });
      assert.equal(health.status, 200);
      assert.equal(health.body.dotlottie, FAKE_DOTLOTTIE_VERSION);

      const dir = await lottieScene('ok', { lottieFile: true });
      for (const [id, animation] of [['lottie-ok', 'media/animation.json'], ['lottie-zip', 'media/animation.lottie']]) {
        const submitted = await api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, variables: { ...variables, animation } } });
        assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
        assert.equal((await finished(api, id)).status, 'done');
      }
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir, '_vendor', 'dotlottie'))).sort(), [...DOTLOTTIE_FILES].sort());
      assert.equal(await readFile(path.join(media.mediaRoot, dir, '_vendor', 'dotlottie', 'index.js'), 'utf8'), FAKE_DOTLOTTIE_FILES['index.js']);
      assert.equal((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render').length, 2);
    } finally {
      await api.close();
    }
  });

  it('refuses at submit (nothing queued): bad variables, a missing animation, a foreign or linked _vendor/dotlottie', async () => {
    const api = await startService(media);
    try {
      const submit = (id, dir, vars = variables) => api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, variables: vars } });

      const dir = await lottieScene('checks');
      let response = await submit('l-bad-frames', dir, { ...variables, animation_frames: '60' });
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_value']);
      response = await submit('l-no-vars', dir, null);
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_value']);
      response = await submit('l-missing', dir, { ...variables, animation: 'media/animation.lottie' });
      assert.deepEqual([response.status, response.body.error.code], [422, 'not_found']);

      const foreign = await lottieScene('foreign');
      await mkdir(path.join(media.mediaRoot, foreign, '_vendor', 'dotlottie'), { recursive: true });
      await writeFile(path.join(media.mediaRoot, foreign, '_vendor', 'dotlottie', 'evil.js'), 'x');
      response = await submit('l-foreign', foreign);
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_path']);

      const linked = await lottieScene('linked');
      await mkdir(path.join(media.mediaRoot, linked, '_vendor'), { recursive: true });
      await symlink(media.dotlottieDir, path.join(media.mediaRoot, linked, '_vendor', 'dotlottie'));
      response = await submit('l-linked', linked);
      assert.deepEqual([response.status, response.body.error.code], [422, 'path_escape']);

      assert.equal((await api.request('GET', '/renders/l-foreign')).status, 404, 'nothing queued');
      assert.deepEqual((await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render'), []);
    } finally {
      await api.close();
    }
  });

  it('without verified dotLottie files: /health dotlottie null (still ok), lottie renders 503, other renders work', async () => {
    const broken = await makeDotlottieDir(path.join(media.base, 'broken-dotlottie'));
    await writeFile(path.join(broken, 'dotlottie-player.wasm'), 'tampered');
    const api = await startService(media, { dotlottieDir: broken });
    try {
      const health = await api.request('GET', '/health', { token: null });
      assert.deepEqual([health.status, health.body.ok, health.body.dotlottie], [200, true, null]);
      const dir = await lottieScene('no-vendor');
      const response = await api.request('POST', '/renders', { body: { id: 'l-no-vendor', composition_dir: dir, output: 'renders/l-no-vendor/scene.mp4', variables } });
      assert.deepEqual([response.status, response.body.error.code], [503, 'engine_unavailable']);
      const smoke = await api.request('POST', '/renders', { body: { id: 'smoke-ok', composition_dir: 'compositions/smoke', output: 'renders/smoke-ok/video.mp4' } });
      assert.equal(smoke.status, 202);
      assert.equal((await finished(api, 'smoke-ok')).status, 'done');
    } finally {
      await api.close();
    }
  });

  it('a snapshot of a lottie page gets _vendor/dotlottie/ too', async () => {
    const api = await startService(media);
    try {
      const dir = await lottieScene('still');
      const response = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/lottie', variables } });
      assert.equal(response.status, 200, JSON.stringify(response.body));
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir, '_vendor', 'dotlottie'))).sort(), [...DOTLOTTIE_FILES].sort());
    } finally {
      await api.close();
    }
  });

  it('Remotion has no lottie template (422 unknown_template)', async () => {
    const api = await startService(media);
    try {
      const response = await api.request('POST', '/renders', {
        body: { id: 'rm-lottie', engine: 'remotion', template: 'lottie', composition_dir: 'scenes/ok', output: 'renders/rm-lottie/scene.mp4', frames: 72, variables },
      });
      assert.deepEqual([response.status, response.body.error.code], [422, 'unknown_template']);
    } finally {
      await api.close();
    }
  });
});

describe('lottie network guard (templates/hyperframes/lottie/landscape/lottie-guard.js, T22d)', () => {
  const PAGE = 'http://127.0.0.1:41234/index.html';
  const CDN = 'https://cdn.jsdelivr.net/npm/@lottiefiles/dotlottie-web@0.83.2/dist/dotlottie-player.wasm';

  /** The guard in `vm`, over stubs that record what reaches the "network". */
  async function installGuard({ page = PAGE } = {}) {
    const reached = [];
    class XMLHttpRequest {
      open(method, url) {
        reached.push(['xhr', String(url)]);
      }
    }
    const window = {
      URL,
      location: { href: page },
      fetch: async (input) => {
        reached.push(['fetch', typeof input === 'string' ? input : input.url ?? String(input)]);
        return { ok: true };
      },
      XMLHttpRequest,
      WebAssembly: {
        instantiateStreaming: async (source) => {
          reached.push(['instantiateStreaming', (await source).url]);
          return { instance: {}, module: {} };
        },
        compileStreaming: async (source) => {
          reached.push(['compileStreaming', (await source).url]);
          return {};
        },
      },
    };
    window.window = window;
    const context = vm.createContext(window);
    vm.runInContext(await readFile(path.join(TEMPLATE_DIR, 'lottie-guard.js'), 'utf8'), context);

    return { window, reached, guard: window.__lottieNetworkGuard };
  }

  it('lets the page\'s own files through: relative, same origin, data: and blob:', async () => {
    const { window, reached, guard } = await installGuard();
    await window.fetch('./_vendor/dotlottie/dotlottie-player.wasm');
    await window.fetch('media/animation.json');
    await window.fetch('http://127.0.0.1:41234/media/animation.lottie');
    await window.fetch({ url: 'http://127.0.0.1:41234/media/animation.json' });
    await window.fetch('data:application/octet-stream;base64,AAAA');
    await window.fetch('blob:http://127.0.0.1:41234/6e3a8d3e');
    new window.XMLHttpRequest().open('GET', 'media/animation.json');
    await window.WebAssembly.instantiateStreaming(Promise.resolve({ url: 'http://127.0.0.1:41234/_vendor/dotlottie/dotlottie-player.wasm' }), {});
    await window.WebAssembly.compileStreaming({ url: '' });
    assert.equal(reached.length, 9);
    assert.equal(guard.hits.length, 0);
  });

  it('refuses fetch to another origin without calling the real fetch, and records the hit', async () => {
    const { window, reached, guard } = await installGuard();
    for (const url of [CDN, 'https://unpkg.com/x.wasm', 'http://127.0.0.1:41235/x', 'http://localhost:41234/x', '//cdn.example.com/x', 'ftp://example.com/x']) {
      await assert.rejects(window.fetch(url), /network request blocked \(fetch /, url);
    }
    await assert.rejects(window.fetch({ url: CDN }), /network request blocked \(fetch https:\/\/cdn\.jsdelivr\.net/);
    assert.deepEqual(reached, [], 'the real fetch was never called');
    assert.equal(guard.hits.length, 7);
    assert.deepEqual({ ...guard.hits[0] }, { api: 'fetch', url: CDN });
  });

  it('refuses XMLHttpRequest.open and WebAssembly streaming from another origin', async () => {
    const { window, reached, guard } = await installGuard();
    assert.throws(() => new window.XMLHttpRequest().open('GET', CDN), /network request blocked \(XMLHttpRequest /);
    await assert.rejects(window.WebAssembly.instantiateStreaming(Promise.resolve({ url: CDN }), {}), /network request blocked \(WebAssembly\.instantiateStreaming /);
    await assert.rejects(window.WebAssembly.compileStreaming({ url: CDN }), /network request blocked \(WebAssembly\.compileStreaming /);
    assert.deepEqual(reached, []);
    assert.deepEqual(Array.from(guard.hits, (hit) => hit.api), ['XMLHttpRequest', 'WebAssembly.instantiateStreaming', 'WebAssembly.compileStreaming']);
  });

  it('listeners get the hits, also those recorded before they listened; a throwing listener changes nothing', async () => {
    const { window, guard } = await installGuard();
    await assert.rejects(window.fetch(CDN));
    const seen = [];
    guard.listen((hit) => seen.push(hit.url));
    guard.listen(() => {
      throw new Error('listener bug');
    });
    await assert.rejects(window.fetch('https://unpkg.com/x.wasm'), /network request blocked/);
    assert.deepEqual(seen, [CDN, 'https://unpkg.com/x.wasm']);
  });

  it('treats an unparsable URL as foreign, and a page served from file:// accepts only file: URLs', async () => {
    const { window, guard } = await installGuard();
    await assert.rejects(window.fetch('http://[bad'), /network request blocked/);
    assert.equal(guard.hits.length, 1);

    const local = await installGuard({ page: 'file:///work/scene/index.html' });
    await local.window.fetch('./media/animation.json');
    await local.window.fetch('file:///work/scene/_vendor/dotlottie/index.js');
    await assert.rejects(local.window.fetch(CDN), /network request blocked/);
    assert.equal(local.reached.length, 2);
  });
});
